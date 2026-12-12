<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ProspectiveReleaseFacadeDouble;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;

final class SwitchToBranchListBranchesTest extends TestCase {

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
		ReleaseManagementControls::configure_branch_lister( null, null );
	}

	#[After]
	public function clean_static_lister(): void {
		ReleaseManagementControls::configure_branch_lister( null, null );
		ReleaseManagementFixture::reset_word_press();
	}

	/**
	 * @param (callable(string): bool)|null                                                                $available
	 * @param (callable(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null $lister
	 * @param (callable(string, string): ?array{provider: string, credential_id: string})|null             $package_credential_context
	 */
	private function make_controls(
		ReleaseTrackingFacadeDouble $tracking,
		?callable $available = null,
		?callable $lister = null,
		?callable $package_credential_context = null
	): ReleaseManagementControls {
		$prospective = new ProspectiveReleaseFacadeDouble();
		return new ReleaseManagementControls(
			$tracking,
			$prospective,
			static fn ( string $type, array $repository, string $channel ) => $prospective->list_candidates( $type, $repository, 'prerelease' === $channel ? 'prerelease' : 'stable', '' ),
			$tracking,
			null,
			null,
			null,
			array( $tracking, 'enable' ),
			array( $tracking, 'last_check' ),
			array( $tracking, 'return_to_branch' ),
			array( $tracking, 'preview_return_to_branch' ),
			array( $tracking, 'return_provider_available' ),
			array( $tracking, 'has_unresolved_attempt' ),
			array( $tracking, 'lookup_return_branch' ),
			array( $tracking, 'read_switch_check' ),
			array( $tracking, 'save_switch_check' ),
			array( $tracking, 'check_switch_readiness' ),
			array( $tracking, 'set_deployment_policy_manual' ),
			$available,
			$lister,
			$package_credential_context
		);
	}

	public function test_switch_to_branch_hides_list_branches_when_provider_lacks_capability(): void {
		$status   = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$controls = $this->make_controls( $tracking, static fn (): bool => false );
		$package  = new PackageProjection( 'release_asset', 'plugin' );

		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-return-lookup', $html );
		self::assertStringNotContainsString( 'data-ran-booster-return-branch-list', $html );
		self::assertStringNotContainsString( 'data-ran-booster-return-branch-picker-panel', $html );
	}

	public function test_switch_to_branch_shows_list_branches_when_provider_supports_capability(): void {
		$status   = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$controls = $this->make_controls(
			$tracking,
			static fn ( string $provider ): bool => 'gh' === $provider
		);
		$package  = new PackageProjection( 'release_asset', 'plugin' );

		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-return-lookup', $html );
		self::assertStringContainsString( 'data-ran-booster-return-branch-list', $html );
		self::assertStringContainsString( 'data-ran-booster-return-list-action="ran_booster_branch_return_list"', $html );
		self::assertStringContainsString( 'data-ran-booster-return-branch-picker-panel', $html );
	}

	public function test_ajax_return_branch_list_returns_bounded_branches_and_handles_rate_limit(): void {
		$status   = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$controls = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			static fn (): array => array(
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'branches'       => array( 'main', 'develop' ),
					'default_branch' => 'main',
					'partial'        => false,
					'partial_reason' => null,
					'message'        => '',
				),
			)
		);

		$nonce  = 'nonce-for-' . $tracking->nonce_action( 'return_preflight', 'plugin', $status->identifier(), $status->source_revision() );
		$result = $controls->process_return_branch_list_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $nonce,
			)
		);

		self::assertTrue( $result['successful'] );
		self::assertSame( 'ready', $result['code'] );
		self::assertSame( array( 'main', 'develop' ), $result['data']['branches'] );
		self::assertSame( 'main', $result['data']['default_branch'] );

		$rate_limited_controls = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			static fn (): array => array(
				'success' => false,
				'status'  => 429,
				'data'    => array(
					'reason'     => 'lookup_rate_limited',
					'rate_limit' => array(
						'provider' => 'GitHub',
						'retry_at' => time() + 600,
					),
					'message'    => 'Rate limited.',
				),
			)
		);
		$limited               = $rate_limited_controls->process_return_branch_list_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertFalse( $limited['successful'] );
		self::assertSame( 'lookup_rate_limited', $limited['code'] );
		self::assertArrayHasKey( 'rate_limit', $limited['data'] );
	}

	public function test_no_js_list_branches_and_select_branch_round_trip(): void {
		$status   = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$controls = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			static fn (): array => array(
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'branches'       => array( 'main', 'release/2.0', 'staging' ),
					'default_branch' => 'main',
					'partial'        => true,
					'partial_reason' => 'limit',
					'message'        => 'Showing the first part of the branch list.',
				),
			)
		);
		$package  = new PackageProjection( 'release_asset', 'plugin' );

		$return_nonce = 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', $status->identifier(), $status->source_revision() );
		$list_url     = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $return_nonce,
				'return_branch_action'     => 'list_branches',
				'return_branch_filter'     => 'rel',
			)
		);

		$parts = wp_parse_url( $list_url );
		self::assertIsArray( $parts );
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		self::assertSame( '1', $query['ran_booster_return_branches'] ?? null );
		self::assertSame( 'rel', $query['ran_booster_return_branch_filter'] ?? null );

		$_GET = $query;
		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'release/2.0', $html );
		self::assertStringNotContainsString( 'staging', $html );
		self::assertStringContainsString( 'Showing the first part of the branch list.', $html );
		self::assertStringContainsString( 'name="select_return_branch"', $html );

		$select_url   = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $return_nonce,
				'select_return_branch'     => 'release/2.0',
			)
		);
		$select_parts = wp_parse_url( $select_url );
		self::assertIsArray( $select_parts );
		parse_str( (string) ( $select_parts['query'] ?? '' ), $select_query );
		self::assertSame( 'release/2.0', $select_query['ran_booster_return_branch'] ?? null );
		self::assertSame( 'return_branch_selected', $select_query['ran_booster_release_result'] ?? null );
	}

	public function test_no_js_list_branches_preserves_typed_branch_and_special_characters_in_query(): void {
		$status   = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$controls = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			static fn (): array => array(
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'branches'       => array( 'main', 'feat/a&b#1', 'staging' ),
					'default_branch' => 'main',
					'partial'        => false,
					'partial_reason' => null,
					'message'        => '',
				),
			)
		);
		$package  = new PackageProjection( 'release_asset', 'plugin' );

		$return_nonce = 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', $status->identifier(), $status->source_revision() );
		$list_url     = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $return_nonce,
				'target_branch'            => 'feat/a&b#1',
				'return_branch_action'     => 'list_branches',
				'return_branch_filter'     => 'a&b#1',
			)
		);

		self::assertStringNotContainsString( 'feat/a&b#1', $list_url, 'Special characters & and # must be rawurlencoded in redirect URLs.' );
		$parts = wp_parse_url( $list_url );
		self::assertIsArray( $parts );
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		self::assertSame( 'feat/a&b#1', $query['ran_booster_return_branch'] ?? null );
		self::assertSame( 'a&b#1', $query['ran_booster_return_branch_filter'] ?? null );

		$_GET = $query;
		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'value="feat/a&amp;b#1"', $html );
		self::assertStringContainsString( 'feat/a&amp;b#1', $html );
		self::assertStringNotContainsString( 'staging', $html );

		$select_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $return_nonce,
				'select_return_branch'     => 'feat/a&b#1',
			)
		);
		self::assertStringNotContainsString( 'feat/a&b#1', $select_url );
		$select_parts = wp_parse_url( $select_url );
		self::assertIsArray( $select_parts );
		parse_str( (string) ( $select_parts['query'] ?? '' ), $select_query );
		self::assertSame( 'feat/a&b#1', $select_query['ran_booster_return_branch'] ?? null );
	}

	public function test_switch_to_branch_credential_errors_link_credentials_only_with_authority_in_ajax_and_no_js_paths(): void {
		$status                          = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$tracking                        = new ReleaseTrackingFacadeDouble( $status );
		$tracking->return_lookup_result  = array(
			'successful' => false,
			'code'       => 'provider_credential_rejected',
		);
		$tracking->return_preview_result = array(
			'successful' => false,
			'code'       => 'provider_access_denied',
		);
		$controls                        = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			static fn (): array => array(
				'success' => false,
				'status'  => 401,
				'data'    => array(
					'reason'          => 'credential_rejected',
					'message'         => 'The Git provider rejected the selected credential. Replace or update it.',
					'credential_link' => array(
						'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-55',
						'label' => 'Check saved credentials',
					),
				),
			),
			static fn (): array => array(
				'provider'      => 'gh',
				'credential_id' => 'cred-55',
			)
		);
		$package                         = new PackageProjection( 'release_asset', 'plugin' );
		$nonce                           = 'nonce-for-' . $tracking->nonce_action( 'return_preflight', 'plugin', $status->identifier(), $status->source_revision() );
		$ajax_request                    = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => $status->identifier(),
			'expected_source_revision' => (string) $status->source_revision(),
			'target_branch'            => 'main',
			'_wpnonce'                 => $nonce,
		);

		// 1. Authorized (CredentialAuthority::held()): lookup + preflight JSON payloads carry closed credential_link.
		$lookup_ok = $controls->process_return_branch_lookup_request( $ajax_request );
		self::assertFalse( $lookup_ok['successful'] );
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-55',
				'label' => 'Check saved credentials',
			),
			$lookup_ok['data']['credential_link'] ?? null
		);

		$preflight_ok = $controls->process_return_preflight_request( $ajax_request );
		self::assertFalse( $preflight_ok['successful'] );
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-55',
				'label' => 'Check saved credentials',
			),
			$preflight_ok['data']['credential_link'] ?? null
		);

		// 2. Authorized no-JS List branches renders the credential link inside the picker status.
		$return_nonce = 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', $status->identifier(), $status->source_revision() );
		$list_url     = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'_wpnonce'                 => $return_nonce,
				'return_branch_action'     => 'list_branches',
			)
		);
		$list_parts   = wp_parse_url( $list_url );
		self::assertIsArray( $list_parts );
		parse_str( (string) ( $list_parts['query'] ?? '' ), $list_query );
		$_GET = $list_query;
		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$authorized_html = (string) ob_get_clean();
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-55">Check saved credentials</a>',
			$authorized_html
		);

		// 3. Unauthorized (lacking activate_plugins): omits credential_link in AJAX and suppresses link in no-JS view.
		$previous_caps                            = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'update_plugins'   => true,
			'activate_plugins' => false,
		);
		try {
			$lookup_denied = $controls->process_return_branch_lookup_request( $ajax_request );
			self::assertFalse( $lookup_denied['successful'] );
			self::assertArrayNotHasKey( 'credential_link', $lookup_denied['data'] );
			self::assertStringNotContainsString( 'cred-55', (string) wp_json_encode( $lookup_denied ) );

			$preflight_denied = $controls->process_return_preflight_request( $ajax_request );
			self::assertFalse( $preflight_denied['successful'] );
			self::assertArrayNotHasKey( 'credential_link', $preflight_denied['data'] );

			ob_start();
			$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
			$unauthorized_html = (string) ob_get_clean();
		} finally {
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
		self::assertStringContainsString( 'The Git provider rejected the selected credential. Replace or update it.', $unauthorized_html );
		self::assertStringNotContainsString( 'Check saved credentials', $unauthorized_html );
		self::assertStringNotContainsString( 'cred-55', $unauthorized_html );
	}
}
