<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../../Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once __DIR__ . '/../../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../../Support/NonceFieldHttpFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RuntimeException;
use RAN\Tests\Admin\ReleaseManagement\Support\ProspectiveReleaseFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\UnreadSecretCanary;

final class ReleaseManagementProspectiveAdministrationTest extends TestCase {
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
		$tracking     = new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls     = new \RAN\Admin\ReleaseManagement\ReleaseManagementControls(
			$tracking,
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
					array(
						'release_id'           => 'release:opaque/042',
						'tag'                  => 'v1.2.3-rc.1',
						'version'              => '1.2.3-rc.1',
						'prerelease'           => true,
						'published_at'         => '2026-07-28T09:00:00Z',
						'expected_asset_names' => array( 'package-1.2.3-rc.1.zip' ),
						'untrusted'            => 'drop-me',
					),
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

		self::assertSame( 'list_candidates', $prospective->calls[0][0] );
		self::assertSame(
			array(
				'provider'      => 'acme',
				'repository'    => 'workspace/example',
				'credential_id' => 'profile_1',
			),
			$prospective->calls[0][2]
		);
		self::assertSame( array( 'inspect', 'plugin', $prospective->calls[0][2], 'release:opaque/042', 'v1.2.3-rc.1', 'prerelease' ), $prospective->calls[1] );
		self::assertSame( array( 'install', 'plugin', $prospective->calls[0][2], 'release:opaque/042', 'v1.2.3-rc.1', $fingerprint, 'prerelease' ), $prospective->calls[2] );
	}

	/** @return array<string, array{int}> */
	public static function valid_nonce_ticks(): array {
		return array(
			'current tick'  => array( 1 ),
			'previous tick' => array( 2 ),
		);
	}

	#[DataProvider( 'valid_nonce_ticks' )]
	public function test_prospective_nonce_accepts_both_valid_ticks_and_rejects_an_invalid_nonce( int $tick ): void {
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = $tick;
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::success(
			'release_candidates_available',
			array(
				'channel'    => 'prerelease',
				'candidates' => array(
					array(
						'release_id'           => 'release:opaque/042',
						'tag'                  => 'v1.2.3-rc.1',
						'version'              => '1.2.3-rc.1',
						'prerelease'           => true,
						'published_at'         => '2026-07-28T09:00:00Z',
						'expected_asset_names' => array( 'package-1.2.3-rc.1.zip' ),
					),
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
		$controls = ReleaseManagementFixture::controls();
		ob_start();
		$controls->render_advanced_source_section(
			'create',
			'plugin',
			'release_asset',
			null,
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create'
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="expected_type" value="plugin"', $html );
		self::assertStringContainsString( 'data-ran-booster-release-switch-branch hidden>Use branch</button>', $html );
		self::assertStringNotContainsString( 'Use Branch tracking instead', $html );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local interaction conformance read.
		$script = file_get_contents( dirname( __DIR__, 3 ) . '/assets/ran-booster-release-management.js' );
		self::assertIsString( $script );
		self::assertStringContainsString( "form.elements.namedItem('ran_booster[action]')", $script );
		self::assertStringContainsString( 'branchAction.disabled = true', $script );
		self::assertStringContainsString( 'branchAction.disabled = branchActionWasDisabled', $script );
		self::assertStringNotContainsString( 'Refresh releases before installing', $script );
	}

	public function test_prospective_pane_uses_trimmed_copy_for_plugins_and_themes(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$controls = ReleaseManagementFixture::controls();
			ob_start();
			$controls->render_advanced_source_section(
				'create',
				$type,
				'release_asset',
				null,
				'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's-create'
			);
			$html = (string) ob_get_clean();

			self::assertStringContainsString( 'Preview also includes alpha, beta and release-candidate builds. Drafts remain excluded.', $html, $type );
			self::assertStringContainsString( 'Advanced: release track', $html, $type );
			self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-release-advanced"', $html, $type );
			self::assertStringContainsString(
				'<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none" data-ran-booster-toggle-status role="status">Off</span>',
				$html,
				$type
			);
			self::assertMatchesRegularExpression(
				'/<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="release-channel">.*?<\/span><\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none" data-ran-booster-toggle-status role="status">Off<\/span>\s*<\/div>/s',
				$html,
				$type
			);
			self::assertStringContainsString( 'data-ran-booster-release-select', $html, $type );
			self::assertStringContainsString( 'data-ran-booster-release-field-error', $html, $type );
			self::assertStringContainsString( 'Use branch', $html, $type );
			self::assertStringContainsString( 'Published releases', $html, $type );
			self::assertStringContainsString( 'name="ran_booster_release_install_another"', $html, $type );
			self::assertStringContainsString( 'data-ran-booster-release-install hidden', $html, $type );
			self::assertStringNotContainsString( 'Checked. Nothing is installed yet.', $html, $type );
			self::assertStringNotContainsString( 'as well as stable releases', $html, $type );
			self::assertStringNotContainsString( 'Choose one exact release, inspect it', $html, $type );
			self::assertStringNotContainsString( 'Choose a repository above, then select Releases', $html, $type );
			self::assertStringNotContainsString( 'The exact published release was checked', $html, $type );
			self::assertStringNotContainsString( 'Check the saved release track for eligible candidates.', $html, $type );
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
		self::assertStringNotContainsString(
			'secret',
			(string) \RAN\Admin\ReleaseManagement\wp_json_encode( $outcome )
		);
	}

	public function test_denied_capability_and_unavailable_nonce_authority_stop_before_provider_work(): void {
		foreach ( array( 'denied', 'empty', 'throw' ) as $mode ) {
			$prospective = new ProspectiveReleaseFacadeDouble();
			if ( 'denied' === $mode ) {
				$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'install_plugins' );
			} else {
				$prospective->nonce_failure = $mode;
			}
			$controls = ReleaseManagementFixture::controls( prospective: $prospective );

			$outcome = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates' ) );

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
				$request     = $this->request( $operation );
				unset( $request['ran_booster']['credential_id'] );
				if ( '' !== $field ) {
					$request['ran_booster'][ $field ] = 'profile_1';
				}
				$request['ran_booster_release_install_nonce'] = $this->nonce( 'install', 'plugin' );
				$request['release_id']                        = '42';
				$request['release_tag']                       = 'v1.2.3';
				$request['release_fingerprint']               = 'v2:' . str_repeat( 'b', 64 );

				$outcome = ReleaseManagementFixture::controls( prospective: $prospective )->process_prospective_request( $operation, $request );

				$label = $operation . ':' . $field;
				self::assertSame( '' === $field, 'forbidden' !== $outcome['code'], $label );
				self::assertSame( '' === $field, array() !== $prospective->calls, $label );
			}
		}
	}

	public function test_invalid_fingerprint_and_channel_stop_before_provider_work(): void {
		$prospective = new ProspectiveReleaseFacadeDouble();
		$controls    = ReleaseManagementFixture::controls( prospective: $prospective );
		$request     = array_merge(
			$this->request( 'install' ),
			array(
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_fingerprint'               => 'invalid',
				'ran_booster_release_install_nonce' => $this->nonce( 'install', 'plugin' ),
			)
		);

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
		$controls    = ReleaseManagementFixture::controls( prospective: $prospective );
		$request     = array_merge(
			$this->request( 'inspect' ),
			array(
				'release_id'  => $release_id,
				'release_tag' => 'v1.2.3',
			)
		);

		$outcome = $controls->process_prospective_request( 'inspect', $request );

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

		$outcome = $controls->process_prospective_request(
			'list_candidates',
			$this->request( 'list_candidates', 'plugin', 'partial' )
		);
		self::assertFalse( $outcome['successful'] );
		self::assertSame( 'unsupported_provider', $outcome['code'] );
		self::assertSame( array(), $outcome['data'] );
	}

	public function test_prospective_callbacks_keep_empty_and_mixed_listing_metadata_and_only_exact_digest_refinement(): void {
		$report = array(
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
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'stable', 'prerelease' ) as $channel ) {
				foreach ( array( array(), array( self::candidate() ) ) as $candidates ) {
					$prospective                             = new ProspectiveReleaseFacadeDouble();
					$data                                    = array(
						'candidates'       => $candidates,
						'channel'          => $channel,
						'search_exhausted' => true,
						'diagnostics'      => $report,
					);
					$prospective->results['list_candidates'] = array() === $candidates ? ProspectiveReleaseResult::failure( 'no_releases', $data ) : ProspectiveReleaseResult::success( 'release_candidates_available', $data );
					$controls                                = ReleaseManagementFixture::controls( prospective: $prospective );
					$result                                  = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', $type, channel: $channel ) );
					self::assertSame( array() !== $candidates, $result['successful'] );
					self::assertSame( $report, $result['data']['diagnostics'] );
					self::assertTrue( $result['data']['search_exhausted'] );
					self::assertSame( $channel, $result['data']['channel'] );
					$data['diagnostics']['context']          = 'remote sentence';
					$data['search_exhausted']                = 'true';
					$prospective->results['list_candidates'] = array() === $candidates ? ProspectiveReleaseResult::failure( 'no_releases', $data ) : ProspectiveReleaseResult::success( 'release_candidates_available', $data );
					$result                                  = $controls->process_prospective_request( 'list_candidates', $this->request( 'list_candidates', $type, channel: $channel ) );
					self::assertSame( array() !== $candidates, $result['successful'] );
					$projected_candidates = $result['data']['candidates'];
					self::assertIsArray( $projected_candidates );
					$without_proof = array();
					foreach ( $projected_candidates as $projected_candidate ) {
						self::assertIsArray( $projected_candidate );
						self::assertIsString( $projected_candidate['listing_proof'] ?? null );
						self::assertNotSame( '', $projected_candidate['listing_proof'] );
						unset( $projected_candidate['listing_proof'] );
						$without_proof[] = $projected_candidate;
					}
					self::assertSame( $candidates, $without_proof );
					self::assertNull( $result['data']['diagnostics'] );
					self::assertNull( $result['data']['search_exhausted'] );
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
			$request                         = $this->request( 'inspect' );
			$request['release_id']           = '42';
			$request['release_tag']          = 'v1.2.3';
			$result                          = $controls->process_prospective_request( 'inspect', $request );
			self::assertFalse( $result['successful'] );
			self::assertSame(
				in_array( $detail, $allowed_reasons, true ) ? array( 'rejection_reason' => $detail ) : array(),
				$result['data']
			);
		}
	}

	public function test_prospective_controls_forward_initial_policy_to_nonce_action_and_install(): void {
		$facade = new class() extends \RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade {
			/** @var array{nonce_policy: ?\RAN\Deployment\DeploymentPolicy, install_policy: ?\RAN\Deployment\DeploymentPolicy} */
			public array $captured = array(
				'nonce_policy'   => null,
				'install_policy' => null,
			);

			public function __construct() {}

			public function nonce_action( string $operation, string $type, ?string $expected_identifier = null, \RAN\Deployment\DeploymentPolicy $initial_policy = \RAN\Deployment\DeploymentPolicy::MANUAL, bool $connect = false ): string {
				unset( $expected_identifier, $connect );
				$this->captured['nonce_policy'] = $initial_policy;

				return 'prospective-' . $operation . '-' . $type . '-' . $initial_policy->value;
			}

			public function supported_provider_codes( string $type ): array {
				unset( $type );

				return array( 'gh' );
			}

			public function list_candidates( string $type, array $repository_request, string $channel ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $channel );

				return ProspectiveReleaseResult::failure( 'no_releases' );
			}

			public function inspect( string $type, array $repository_request, string $release_id, string $tag, string $channel, ?string $expected_identifier = null, \RAN\Deployment\DeploymentPolicy $initial_policy = \RAN\Deployment\DeploymentPolicy::MANUAL, bool $connect = false ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $release_id, $tag, $channel, $expected_identifier, $initial_policy, $connect );

				return ProspectiveReleaseResult::failure( 'release_invalid' );
			}

			public function install( string $type, array $repository_request, string $release_id, string $tag, string $expected_fingerprint, string $channel, ?string $expected_identifier = null, \RAN\Deployment\DeploymentPolicy $initial_policy = \RAN\Deployment\DeploymentPolicy::MANUAL, bool $connect = false, bool $confirm_older = false, bool $confirm_replace = true ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $connect, $confirm_older, $confirm_replace );
				$this->captured['install_policy'] = $initial_policy;

				return ProspectiveReleaseResult::success(
					'installed',
					array(
						'identifier' => 'example/example.php',
						'version'    => '1.2.3',
					)
				);
			}
		};

		$tracking = new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls = new \RAN\Admin\ReleaseManagement\ReleaseManagementControls(
			$tracking,
			$facade,
			static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'no_releases' )
		);

		$outcome = $controls->process_prospective_request(
			'install',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster_release_install_nonce' => 'nonce-for-prospective-install-plugin-disabled',
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
				'release_channel'                   => 'stable',
				'ran_booster'                       => array(
					'provider'          => 'gh',
					'repository'        => 'owner/example',
					'deployment_policy' => 'disabled',
				),
			)
		);

		self::assertTrue( $outcome['successful'] );
		self::assertSame( \RAN\Deployment\DeploymentPolicy::DISABLED, $facade->captured['nonce_policy'] );
		self::assertSame( \RAN\Deployment\DeploymentPolicy::DISABLED, $facade->captured['install_policy'] );
	}

	public function test_prospective_controls_bind_initial_policy_on_inspect_and_install_and_support_install_another_redirect(): void {
		$facade = new class() extends \RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade {
			/** @var list<array{operation: string, policy: \RAN\Deployment\DeploymentPolicy}> */
			public array $nonce_calls = array();

			/** @var list<\RAN\Deployment\DeploymentPolicy> */
			public array $install_policies = array();

			public function __construct() {}

			public function nonce_action( string $operation, string $type, ?string $expected_identifier = null, \RAN\Deployment\DeploymentPolicy $initial_policy = \RAN\Deployment\DeploymentPolicy::MANUAL, bool $connect = false ): string {
				unset( $expected_identifier, $connect );
				$this->nonce_calls[] = array(
					'operation' => $operation,
					'policy'    => $initial_policy,
				);

				return 'prospective-release-' . $operation . '-' . $type . '-' . $initial_policy->value;
			}

			public function supported_provider_codes( string $type ): array {
				unset( $type );

				return array( 'gh' );
			}

			public function list_candidates( string $type, array $repository_request, string $channel ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $channel );

				return ProspectiveReleaseResult::failure( 'operation_failed' );
			}

			public function inspect( string $type, array $repository_request, string $release_id, string $tag, string $channel, ?string $expected_identifier = null, \RAN\Deployment\DeploymentPolicy $initial_policy = \RAN\Deployment\DeploymentPolicy::MANUAL, bool $connect = false ): ProspectiveReleaseResult {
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

			public function install( string $type, array $repository_request, string $release_id, string $tag, string $expected_fingerprint, string $channel, ?string $expected_identifier = null, \RAN\Deployment\DeploymentPolicy $initial_policy = \RAN\Deployment\DeploymentPolicy::MANUAL, bool $connect = false, bool $confirm_older = false, bool $confirm_replace = true ): ProspectiveReleaseResult {
				unset( $type, $repository_request, $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $connect, $confirm_older, $confirm_replace );
				$this->install_policies[] = $initial_policy;

				return ProspectiveReleaseResult::success(
					'installed',
					array(
						'identifier' => 'example/example.php',
						'version'    => '1.2.3',
					)
				);
			}
		};

		$tracking = new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls = new \RAN\Admin\ReleaseManagement\ReleaseManagementControls(
			$tracking,
			$facade,
			static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'operation_failed' )
		);

		$inspect_request                                     = $this->request( 'inspect' );
		$inspect_request['_wpnonce']                         = 'nonce-for-prospective-release-inspect-plugin-manual';
		$inspect_request['release_id']                       = '42';
		$inspect_request['release_tag']                      = 'v1.2.3';
		$inspect_request['ran_booster']['credential_id']     = '';
		$inspect_request['ran_booster']['deployment_policy'] = 'automatic';
		$inspected = $controls->process_prospective_request( 'inspect', $inspect_request );
		self::assertTrue( $inspected['successful'] );
		self::assertSame(
			'nonce-for-prospective-release-install-plugin-automatic',
			$inspected['data']['install_nonce'] ?? null
		);

		$install_request                                      = $inspect_request;
		$install_request['ran_booster_release_install_nonce'] = (string) ( $inspected['data']['install_nonce'] ?? '' );
		$install_request['release_fingerprint']               = 'v2:' . str_repeat( 'a', 64 );
		$installed = $controls->process_prospective_request( 'install', $install_request );
		self::assertTrue( $installed['successful'] );
		self::assertSame( array( \RAN\Deployment\DeploymentPolicy::AUTOMATIC ), $facade->install_policies );

		// A mismatched deployment_policy fails nonce verification before reaching the install facade.
		$tampered                                     = $install_request;
		$tampered['ran_booster']['deployment_policy'] = 'disabled';
		$rejected                                     = $controls->process_prospective_request( 'install', $tampered );
		self::assertFalse( $rejected['successful'] );
		self::assertSame( 'invalid_request', $rejected['code'] );
		self::assertCount( 1, $facade->install_policies );

		// Admin-post install with ran_booster_release_install_another=1 redirects back to the create screen.
		$_POST = $install_request + array( 'ran_booster_release_install_another' => '1' );
		try {
			$controls->handle_prospective_install();
		} catch ( RuntimeException $redirect ) {
			self::assertSame( 'native-redirect', $redirect->getMessage() );
			$location = (string) ( $GLOBALS['ran_booster_release_management_test_redirect'] ?? '' );
			self::assertStringContainsString( 'page=ran-booster-plugins-create', $location );
			self::assertStringContainsString( 'ran_booster_release_result=installed', $location );
			self::assertStringContainsString( 'ran_booster_release_success=1', $location );
		} finally {
			$_POST = array();
		}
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

	#[DataProvider( 'install_types' )]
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
		$request                         = array_merge(
			$this->request( 'install', $type ),
			array(
				'release_id'                        => '84',
				'release_tag'                       => 'v2.0.0',
				'release_fingerprint'               => $fingerprint,
				'ran_booster_release_install_nonce' => $this->nonce( 'install', $type ),
			)
		);

		$outcome = $controls->process_prospective_request( 'install', $request );

		self::assertTrue( $outcome['successful'] );
		self::assertSame( $identifier, $outcome['identifier'] );
		self::assertSame( array( 'install', $type, $request['ran_booster'], '84', 'v2.0.0', $fingerprint, 'stable' ), $prospective->calls[0] );
	}


	/** @return iterable<string, array{string,string}> */
	public static function install_types(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php' );
		yield 'theme' => array( 'theme', 'example-theme' );
	}

	public function test_ajax_handler_emits_only_the_bounded_production_envelope(): void {
		$prospective                             = new ProspectiveReleaseFacadeDouble();
		$prospective->results['list_candidates'] = ProspectiveReleaseResult::success(
			'release_candidates_available',
			array(
				'candidates' => array(
					array(
						'release_id'           => '42',
						'tag'                  => 'v1.2.3',
						'version'              => '1.2.3',
						'prerelease'           => false,
						'published_at'         => '2026-07-28T09:00:00Z',
						'expected_asset_names' => array( 'package.zip' ),
					),
				),
			)
		);
		$controls                                = ReleaseManagementFixture::controls( prospective: $prospective );
		$response                                = $controls->process_prospective_list_htmx_request( $this->request( 'list_candidates' ) );

		self::assertSame( 200, $response['status'] );
		self::assertStringContainsString( 'data-ran-booster-prospective-list-fragment', $response['html'] );
		self::assertStringContainsString( 'data-state="available"', $response['html'] );
		self::assertStringContainsString( 'data-release-tag="v1.2.3"', $response['html'] );
	}

	public function test_browser_prospective_handoff_decodes_slashed_locator_and_opaque_repository_id_once(): void {
		$locator      = "owner\\team/repo'name";
		$provider_id  = "opaque\\id'42";
		$fingerprint  = 'v2:' . str_repeat( 'd', 64 );
		$descriptor   = new \RAN\RepositoryProvider\RepositoryDescriptor(
			\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
			$locator,
			'repo-name',
			$provider_id,
			false,
			'main',
			null
		);
		$seen_lookups = array();
		$provider     = $this->createMockForIntersectionOfInterfaces(
			array(
				\RAN\RepositoryProvider\RepositoryProvider::class,
				\RAN\RepositoryProvider\RepositoryReleaseSupport::class,
			)
		);
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/repo' );
		$provider->method( 'release_details_url' )->willReturn( 'https://github.com/owner/repo/releases/tag/v1.2.3' );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( \RAN\RepositoryProvider\RepositoryLookupRequest $request ) use ( &$seen_lookups, $descriptor ): \RAN\RepositoryProvider\RepositoryDescriptor {
				$seen_lookups[] = $request;
				return $descriptor;
			}
		);
		$provider->method( 'list_releases' )->willReturn(
			array(
				'candidates' => array(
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
			)
		);
		$provider->method( 'resolve_release' )->willReturn(
			array(
				'repository_identity' => $provider_id,
				'release_identity'    => '42',
				'tag'                 => 'v1.2.3',
				'draft'               => false,
				'prerelease'          => false,
				'details_url'         => 'https://github.com/owner/repo/releases/tag/v1.2.3',
				'commit_identity'     => str_repeat( 'a', 40 ),
				'artifact_filename'   => 'example-1.2.3.zip',
				'artifact_identity'   => '42',
				'artifact_size'       => 24,
				'artifact_sha256'     => str_repeat( 'a', 64 ),
				'assurance_facts'     => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => true,
					'publication_immutable'         => true,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'download'            => array(
					'url'             => 'https://github.com/owner/repo/releases/download/v1.2.3/example-1.2.3.zip',
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);
		$bridge = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $p, string $t, string $l, string $id, string $tag, string $ch, array $context ) use ( $fingerprint ): array {
				unset( $p, $t, $l, $id, $tag, $ch );
				return array(
					'ok'             => true,
					'code'           => 'release_inspected',
					'value'          => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::inspection_to_facts(
						$context,
						new \RAN\RepositoryProvider\RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', $fingerprint )
					),
					'retry_after'    => null,
					'cleanup_status' => 'complete',
					'rejections'     => null,
					'fault'          => null,
				);
			}
		) )->bridge();
		self::assertInstanceOf( \RAN\RepositoryProvider\RepositoryProvider::class, $provider );
		$registry = new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) );
		$resolver = new \RAN\PackageRepositoryRequestResolver( $registry );
		$reader   = new \RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader( $resolver, $registry, $bridge );
		$facade   = new \RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade(
			$resolver,
			$this->createStub( \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor::class ),
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			$this->createStub( \RAN\WordPress\WordPressUpdaterLock::class ),
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			release_bridge: $bridge
		);
		$tracking = new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$controls = new \RAN\Admin\ReleaseManagement\ReleaseManagementControls(
			$tracking,
			$facade,
			array( $reader, 'read' )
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
		foreach ( array( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$policy_request                                     = $inspect_request;
			$policy_request['ran_booster']['deployment_policy'] = $policy->value;
			$policy_inspected                                   = $controls->process_prospective_request( 'inspect', $policy_request );
			self::assertTrue( $policy_inspected['successful'], $policy->value );
			self::assertSame( 'release_ready', $policy_inspected['code'], $policy->value );
			self::assertSame(
				'nonce-for-' . $facade->nonce_action( 'install', 'plugin', null, $policy ),
				$policy_inspected['data']['install_nonce'] ?? null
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
		$fingerprint   = 'v2:' . str_repeat( 'c', 64 );
		$descriptor    = new \RAN\RepositoryProvider\RepositoryDescriptor(
			\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
			'owner/example',
			'example',
			'repo-42',
			false,
			'main',
			null
		);
		$artifact_path = tempnam( sys_get_temp_dir(), 'ran-booster-connect-ctrl-' );
		self::assertIsString( $artifact_path );
		$artifact_paths = array( $artifact_path );

		try {
			$make_artifact = static function () use ( &$artifact_paths ): \RAN\RepositoryProvider\RepositoryReleaseArtifact {
				$path = tempnam( sys_get_temp_dir(), 'ran-booster-connect-ctrl-' );
				self::assertIsString( $path );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary artifact.
				file_put_contents( $path, 'verified-release-archive' );
				$artifact_paths[] = $path;

				return new class( $path ) implements \RAN\RepositoryProvider\RepositoryReleaseArtifact {
					private bool $handed_off = false;
					private bool $discarded  = false;

					public function __construct( private string $path ) {
					}

					public function discard(): bool {
						if ( $this->handed_off || $this->discarded ) {
							return true;
						}
						$this->discarded = ! file_exists( $this->path ) || unlink( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
						return $this->discarded;
					}

					public function handoff_to_core(): \RAN\RepositoryProvider\RepositoryReleaseArtifactCustody {
						$this->handed_off = true;

						return \RAN\Tests\Support\TestReleaseArtifactCustody::from_path( $this->path, str_repeat( 'a', 40 ), '1.2.3' );
					}

					public function path(): string {
						return $this->path;
					}

					public function version(): string {
						return '1.2.3';
					}

					public function provider_commit_id(): string {
						return str_repeat( 'a', 40 );
					}

					public function package_root(): string {
						return 'example';
					}

					public function main_file(): string {
						return 'example.php';
					}

					public function identifier( string $package_type ): string {
						return 'plugin' === $package_type ? 'example/example.php' : 'example';
					}
				};
			};

			$provider = $this->createStubForIntersectionOfInterfaces(
				array(
					\RAN\RepositoryProvider\RepositoryProvider::class,
					\RAN\RepositoryProvider\RepositoryReleaseSupport::class,
				)
			);
			$provider->method( 'get_metadata' )->willReturn(
				new \RAN\RepositoryProvider\ProviderMetadata( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' )
			);
			$provider->method( 'resolve_repository' )->willReturn( $descriptor );
			$provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/example' );
			$provider->method( 'release_details_url' )->willReturn( 'https://github.com/owner/example/releases/tag/v1.2.3' );
			$provider->method( 'list_releases' )->willReturn( array( 'candidates' => array() ) );
			$provider->method( 'resolve_release' )->willReturn(
				array(
					'repository_identity' => 'repo-42',
					'release_identity'    => '42',
					'tag'                 => 'v1.2.3',
					'draft'               => false,
					'prerelease'          => false,
					'details_url'         => 'https://github.com/owner/example/releases/tag/v1.2.3',
					'commit_identity'     => str_repeat( 'a', 40 ),
					'artifact_filename'   => 'example.zip',
					'artifact_identity'   => '42',
					'artifact_size'       => 24,
					'artifact_sha256'     => str_repeat( 'a', 64 ),
					'assurance_facts'     => array(
						'exact_artifact_identity'       => true,
						'exact_commit_identity'         => true,
						'exact_reacquisition_supported' => true,
						'exact_release_identity'        => true,
						'provenance_verified'           => true,
						'publication_immutable'         => true,
						'repository_identity_stable'    => true,
						'trusted_digest_source'         => true,
					),
					'download'            => array(
						'url'             => 'https://github.com/owner/example/releases/download/v1.2.3/example.zip',
						'allowed_origins' => array( 'https://github.com' ),
					),
				)
			);
			$connect_inspection = new \RAN\RepositoryProvider\RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', $fingerprint );
			$connect_bridge     = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
				inspect_override: static function ( string $p, string $t, string $l, string $id, string $tag, string $ch, array $context ) use ( $connect_inspection ): array {
					unset( $p, $t, $l, $id, $tag, $ch );
					return array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $connect_inspection ),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					);
				},
				acquire_override: static function ( string $p, string $t, string $l, string $id, string $tag, string $ch, ?string $fp, array $context ) use ( $connect_inspection, $make_artifact ): array {
					unset( $p, $t, $l, $id, $tag, $ch, $fp );
					$artifact = $make_artifact();
					$path     = is_callable( array( $artifact, 'path' ) ) ? $artifact->path() : null;

					return array(
						'ok'             => true,
						'code'           => 'release_acquired',
						'value'          => array(
							'inspection' => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $connect_inspection, $artifact, is_string( $path ) ? $path : null ),
							'artifact'   => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::wrap_artifact( $artifact ),
						),
						'retry_after'    => null,
						'cleanup_status' => 'retained',
						'rejections'     => null,
						'fault'          => null,
					);
				}
			) )->bridge();
			self::assertInstanceOf( \RAN\RepositoryProvider\RepositoryProvider::class, $provider );

			$installed_version = '2.0.0';
			$working_copy      = false;
			$plugin            = new class() extends \RAN\Plugin {
				public string $dynamic_version = '2.0.0';

				public function __construct() {
					$this->file = 'example/example.php';
					$this->name = 'Example';
				}

				public function get_version(): string {
					return $this->dynamic_version;
				}
			};
			$plugins           = $this->createStub( \RAN\Storage\PluginRepository::class );
			$plugins->method( 'is_installed' )->willReturn( true );
			$plugins->method( 'has_management_record' )->willReturn( false );
			$plugins->method( 'installed_plugin_from_file' )->willReturn( $plugin );
			$plugins->method( 'adopt_release' )->willReturn(
				\RAN\Storage\PackageMutationResult::changed( \RAN\Storage\PackageStorageOperation::INSERT )
			);

			$update_calls = 0;
			$executor     = $this->createStub( \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor::class );
			$executor->method( 'update_plugin' )->willReturnCallback(
				static function () use ( &$update_calls, &$installed_version, $plugin ): \RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult {
					++$update_calls;
					$installed_version       = '1.2.3';
					$plugin->dynamic_version = '1.2.3';
					return \RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult::succeeded();
				}
			);

			$lock = $this->createStub( \RAN\WordPress\WordPressUpdaterLock::class );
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
			$source_guard    = new \RAN\Storage\RepositorySourceGuard( $source_guard_db, $this->createStub( \RAN\Storage\Database::class ) );

			$registry = new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) );
			$resolver = new \RAN\PackageRepositoryRequestResolver( $registry );
			$reader   = new \RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader( $resolver, $registry, $connect_bridge );
			$facade   = new \RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade(
				$resolver,
				$executor,
				$plugins,
				$this->createStub( \RAN\Storage\ThemeRepository::class ),
				$lock,
				$registry,
				can_manage: static fn (): bool => true,
				current_user_id: static fn (): int => 7,
				source_guard: $source_guard,
				unresolved_attempt: static fn (): bool => false,
				destination_exists: static fn (): bool => false,
				connect_facts: static function () use ( &$installed_version, &$working_copy ): array {
					return array(
						'update_uri'   => 'https://github.com/owner/example',
						'version'      => $installed_version,
						'working_copy' => $working_copy,
					);
				},
				update_record: static fn (): bool => false,
				release_bridge: $connect_bridge
			);
			$tracking = new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
			$controls = new \RAN\Admin\ReleaseManagement\ReleaseManagementControls(
				$tracking,
				$facade,
				array( $reader, 'read' )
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
			$expected_connect_nonce = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', 'example/example.php', \RAN\Deployment\DeploymentPolicy::MANUAL, true );
			self::assertSame( $expected_connect_nonce, $inspected['data']['install_nonce'] ?? null );

			// Forged/unbound install nonce (missing connect target) and non-connect nonce for the same target are both refused.
			$install_request                                      = $inspect_request;
			$install_request['release_fingerprint']               = $fingerprint;
			$install_request['ran_booster_release_install_nonce'] = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', null, \RAN\Deployment\DeploymentPolicy::MANUAL );
			$install_request['ran_booster']['confirm_replace']    = '1';
			$install_request['ran_booster']['confirm_older']      = '1';
			$wrong_nonce = $controls->process_prospective_request( 'install', $install_request );
			self::assertFalse( $wrong_nonce['successful'] );
			self::assertSame( 'invalid_request', $wrong_nonce['code'] );

			$install_request['ran_booster_release_install_nonce'] = 'nonce-for-' . $facade->nonce_action( 'install', 'plugin', 'example/example.php', \RAN\Deployment\DeploymentPolicy::MANUAL, false );
			$non_connect_nonce                                    = $controls->process_prospective_request( 'install', $install_request );
			self::assertFalse( $non_connect_nonce['successful'] );
			self::assertSame( 'invalid_request', $non_connect_nonce['code'] );
			self::assertSame( 0, $update_calls );

			// Missing confirm_older redirects back to create preserving URL-encoded connect query arg.
			$install_request['ran_booster_release_install_nonce'] = $expected_connect_nonce;
			unset( $install_request['ran_booster']['confirm_older'] );
			$older_redirect = $controls->process_prospective_install_redirect( $install_request );
			self::assertStringContainsString( 'connect=example%2Fexample.php', $older_redirect );
			parse_str( (string) parse_url( $older_redirect, PHP_URL_QUERY ), $older_query ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Local URL fixture.
			self::assertSame( 'ran-booster-plugins-create', $older_query['page'] ?? null );
			self::assertSame( 'example/example.php', $older_query['connect'] ?? null );
			self::assertSame( 'connect_release_older', $older_query['ran_booster_release_result'] ?? null );
			self::assertSame( 0, $update_calls );

			// With confirm_replace + confirm_older, normal Releases Connect redirects to Edit with signed connected notice.
			$install_request['ran_booster']['confirm_older'] = '1';
			$connected_redirect                              = $controls->process_prospective_install_redirect( $install_request );
			parse_str( (string) parse_url( $connected_redirect, PHP_URL_QUERY ), $connected_query ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Local URL fixture.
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
			$wc_redirect                                     = $controls->process_prospective_install_redirect( $wc_install );
			parse_str( (string) parse_url( $wc_redirect, PHP_URL_QUERY ), $wc_query ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Local URL fixture.
			self::assertSame( 'ran-booster-plugins', $wc_query['page'] ?? null );
			self::assertSame( 'example/example.php', $wc_query['package'] ?? null );
			self::assertSame( 'connected_unchanged', $wc_query['ran_booster_release_result'] ?? null );
			self::assertSame( 1, $update_calls, 'Working-copy Releases Connect must not call update_plugin.' );

			// Verify Edit notice copy for both connected and connected_unchanged (#1287 FeedbackFlash).
			$display = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
			ob_start();
			$display->render_operation_notice( 'connected', true, 'plugin', 'example/example.php' );
			$connected_html = (string) ob_get_clean();
			self::assertStringContainsString( 'data-feedback-key="connected"', $connected_html );
			self::assertStringContainsString( 'data-intent="success"', $connected_html );
			self::assertStringContainsString( 'Plugin connected. Booster replaced its files with the published release. WordPress activation was not changed.', $connected_html );

			ob_start();
			$display->render_operation_notice( 'connected_unchanged', true, 'plugin', 'example/example.php' );
			$unchanged_html = (string) ob_get_clean();
			self::assertStringContainsString( 'data-feedback-key="connected_unchanged"', $unchanged_html );
			self::assertStringContainsString( 'data-intent="success"', $unchanged_html );
			self::assertStringContainsString( 'Plugin connected with updates disabled. Its files were not changed.', $unchanged_html );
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
		$prospective                                  = new ProspectiveReleaseFacadeDouble();
		$controls                                     = ReleaseManagementFixture::controls( prospective: $prospective );
		$request                                      = $this->request( 'install' );
		$request['release_id']                        = '42';
		$request['release_tag']                       = 'v1.2.3';
		$request['release_fingerprint']               = 'fp-123';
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
			$captured = \RAN\Tests\Support\HtmxResponseCapture::capture(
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

		$inspect_request                    = $this->request( 'inspect' );
		$inspect_request['release_id']      = '42';
		$inspect_request['release_tag']     = 'v2.0.0';
		$inspect_request['release_version'] = '2.0.0';

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for HTMX prospective inspection assertions.

			// 1. HTMX inspect forwards validated requires_php through execute_prospective_operation() into rendered HTML.
			$prospective->results['inspect'] = ProspectiveReleaseResult::failure(
				'release_invalid',
				array(
					'rejection_reason' => 'package_compatibility_invalid',
					'requires_php'     => '9.0',
				)
			);
			$php_htmx                        = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertSame( 200, $php_htmx['status'] );
			self::assertStringContainsString( 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $php_htmx['html'] );
			self::assertStringNotContainsString( 'WordPress', $php_htmx['html'] );

			// 2. Both requires_php and requires_wordpress forward together; evil prose suffixes are stripped at the controls boundary.
			$prospective->results['inspect'] = ProspectiveReleaseResult::failure(
				'release_invalid',
				array(
					'rejection_reason'   => 'package_compatibility_invalid',
					'requires_php'       => '9.0',
					'requires_wordpress' => '9.9',
				)
			);
			$both_htmx                       = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $both_htmx['html'] );

			$prospective->results['inspect'] = ProspectiveReleaseResult::failure(
				'release_invalid',
				array(
					'rejection_reason' => 'package_compatibility_invalid',
					'requires_php'     => '9.0-visit.evil.example',
				)
			);
			$evil_htmx                       = $controls->process_prospective_inspect_htmx_request( $inspect_request );
			self::assertStringContainsString( 'The published release is not compatible with this WordPress site.', $evil_htmx['html'] );
			self::assertStringNotContainsString( 'visit.evil.example', $evil_htmx['html'] );

			// 3. Install-submit redirect encodes bounded compatibility detail for the signed PRG notice.
			$prospective->results['install'] = ProspectiveReleaseResult::failure(
				'release_invalid',
				array(
					'rejection_reason' => 'package_compatibility_invalid',
					'requires_php'     => '9.0',
				)
			);
			$_POST                           = $inspect_request + array(
				'ran_booster_release_install_nonce' => $this->nonce( 'install', 'plugin' ),
				'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
			);
			try {
				$controls->handle_prospective_install();
			} catch ( RuntimeException $redirect ) {
				self::assertSame( 'native-redirect', $redirect->getMessage() );
				$location = (string) ( $GLOBALS['ran_booster_release_management_test_redirect'] ?? '' );
				self::assertStringContainsString( 'ran_booster_release_result=package_compatibility_invalid', $location );
				self::assertStringContainsString( 'ran_booster_release_detail=php:9.0', $location );
			} finally {
				$_POST = array();
			}
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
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

	private function nonce( string $operation, string $type ): string {
		return 'nonce-for-prospective-release-' . $operation . '-' . $type;
	}

	/**
	 * @param list<string> $expected_asset_names
	 * @return array{release_id:string,tag:string,version:string,prerelease:bool,published_at:string,expected_asset_names:list<string>}
	 */
	private static function candidate(
		string $release_id = '42',
		string $version = '1.2.3',
		array $expected_asset_names = array( 'package.zip' )
	): array {
		return array(
			'release_id'           => $release_id,
			'tag'                  => 'v1.2.3',
			'version'              => $version,
			'prerelease'           => false,
			'published_at'         => '2026-07-28T09:00:00Z',
			'expected_asset_names' => $expected_asset_names,
		);
	}
}
