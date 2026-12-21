<?php
/**
 * Behavioral, escaping, and fail-closed view tests for package list and edit operational states.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionRenderer.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;

final class PackageListStateViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET                                       = array();
		$_POST                                      = array();
		$GLOBALS['ran_booster_bulk_active_plugins'] = array();
		$GLOBALS['ran_booster_test_capabilities']   = array( 'manage_options' => true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $GLOBALS['ran_booster_bulk_active_plugins'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_list_view_enforces_disable_guards_expected_fields_and_redacts_full_commit_sha(): void {
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'exact/exact.php' );
		$packages                                   = array( $this->package() );
		$package_view                               = PackagePagePresenter::plugin();
		$package_providers                          = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$unavailable_html = (string) ob_get_clean();

		self::assertStringContainsString( 'button-update-package"  disabled="disabled"', $unavailable_html );
		self::assertStringNotContainsString( 'name="ran_booster[action]" value="unlink-plugin"', $unavailable_html );
		self::assertStringContainsString( 'value="activate-plugins"', $unavailable_html );
		foreach ( array(
			array( 'expected_provider', 'temporarily-offline' ),
			array( 'expected_provider_repository_id', 'stable-provider-id' ),
			array( 'expected_repository', 'owner/exact-repository' ),
			array( 'expected_branch', 'release' ),
			array( 'expected_package_slug', 'exact' ),
			array( 'expected_deployment_policy', 'automatic' ),
			array( 'expected_source', 'branch' ),
			array( 'expected_source_revision', '1' ),
		) as list( $field, $value ) ) {
			self::assertStringContainsString( 'name="ran_booster[' . $field . ']" value="' . $value . '"', $unavailable_html );
		}

		// Theme list never offers plugin activation bulk actions.
		$package_view      = PackagePagePresenter::theme();
		$package_providers = array( $this->list_provider() );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$theme_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'value="activate-plugins"', $theme_html );
		self::assertStringNotContainsString( 'value="deactivate-plugins"', $theme_html );

		// Missing private credential disables reinstall and links to credentials view.
		$packages     = array( $this->package( true, 'missing_profile' ) );
		$package_view = PackagePagePresenter::plugin();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$missing_cred = (string) ob_get_clean();
		self::assertStringContainsString( 'button-update-package"  disabled="disabled"', $missing_cred );
		self::assertMatchesRegularExpression( '#page=ran-booster&amp;tab=[a-z0-9_-]+&amp;view=credentials#', $missing_cred );

		// Configured private credential with failed attempt keeps reinstall enabled and never leaks full 40-char SHA.
		$package          = $this->package( true, 'agency_profile' );
		$packages         = array( $package );
		$package_activity = array(
			'items'       => array(
				(string) $package->get_identifier() => array(
					'latest'          => $this->attempt( 2, 'failed', null ),
					'last_successful' => $this->attempt( 1, 'succeeded', str_repeat( 'a', 40 ) ),
				),
			),
			'unavailable' => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$failed_html = (string) ob_get_clean();
		self::assertStringNotContainsString( str_repeat( 'a', 40 ), $failed_html );
		self::assertStringNotContainsString( 'button-update-package"  disabled="disabled"', $failed_html );
	}

	public function test_list_view_enforces_attempt_state_settled_reason_and_paused_skip_guards(): void {
		$disabled_msg = 'Set Updates to Manual or Automatic before reinstalling.';
		$review_msg   = 'Review the prior deployment in Activity before reinstalling.';
		$offline_msg  = 'Restore the Git provider before reinstalling.';
		foreach ( array(
			array( DeploymentPolicy::MANUAL, true, 'queued', true, $review_msg ),
			array( DeploymentPolicy::DISABLED, true, 'running', true, $disabled_msg ),
			array( DeploymentPolicy::MANUAL, false, 'queued', true, $offline_msg ),
			array( DeploymentPolicy::MANUAL, true, 'needs_attention', false, null ),
		) as list( $policy, $registered, $state, $spins, $settled ) ) {
			$package = $this->package( true, 'agency_profile' );
			$package->set_deployment_policy( $policy );
			$packages          = array( $package );
			$package_view      = PackagePagePresenter::plugin();
			$package_providers = $registered ? array( $this->list_provider() ) : array();
			$package_activity  = array(
				'items'       => array(
					(string) $package->get_identifier() => array(
						'latest'          => $this->attempt( 3, $state, null ),
						'last_successful' => null,
					),
				),
				'unavailable' => false,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			$tag  = preg_match( '/<button\b[^>]*data-ran-booster-update-button[^>]*>/s', $html, $matches ) ? $matches[0] : '';
			self::assertStringContainsString( 'disabled="disabled"', $tag, $state );
			self::assertSame( $spins, str_contains( $tag, 'ran-booster-update-is-active' ), $state );
			self::assertStringContainsString( 'aria-describedby="ran-booster-reinstall-reason-1"', $tag, $state );
			if ( null !== $settled ) {
				self::assertStringContainsString( 'data-ran-booster-settled-reason="' . $settled . '"', $tag, $state );
			}
		}

		// Resolved needs_attention re-enables reinstall; disabled policy disables reinstall while keeping checkbox enabled.
		$package           = $this->package( true, 'agency_profile' );
		$packages          = array( $package );
		$package_view      = PackagePagePresenter::plugin();
		$package_providers = array( $this->list_provider() );
		$package_activity  = array(
			'items'       => array(
				(string) $package->get_identifier() => array(
					'latest'          => $this->attempt( 5, 'needs_attention', null, true ),
					'last_successful' => null,
				),
			),
			'unavailable' => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		self::assertStringNotContainsString( 'button-update-package"  disabled="disabled"', (string) ob_get_clean() );

		// Paused package maps source_paused to Skipped (never Failed), encodes activity_package (never activity_subject), and keeps edit reinstall enabled.
		$package          = $this->package();
		$packages         = array( $package );
		$package_paused   = array( $package->get_identifier() );
		$package_activity = array(
			'items'       => array(
				(string) $package->get_identifier() => array(
					'latest'          => $this->attempt( 6, 'failed', null, false, 'source_paused' ),
					'last_successful' => null,
				),
			),
			'unavailable' => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$paused_html = (string) ob_get_clean();
		self::assertStringContainsString( '>Paused</span>', $paused_html );
		self::assertStringContainsString( 'data-attempt-state="skipped"', $paused_html );
		self::assertStringNotContainsString( '>Failed</span>', $paused_html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-branch_sources', $paused_html );

		$package_activity['items'][ (string) $package->get_identifier() ]['latest'] = $this->attempt( 7, 'failed', null );
		$expected_filter = 'activity_package=' . rawurlencode( (string) wp_json_encode( array( 'temporarily-offline', 'plugin', 'exact/exact.php' ) ) );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$failed_paused = (string) ob_get_clean();
		self::assertStringContainsString( $expected_filter, $failed_paused );
		self::assertStringNotContainsString( 'activity_subject', $failed_paused );

		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->edit_provider() ),
		);
		$package_paused            = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$paused_edit = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="1"', $paused_edit );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-branch_sources', $paused_edit );
	}

	public function test_release_managed_list_and_edit_isolate_core_and_addon_forms_and_escape_status(): void {
		$package = $this->package();
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$packages                  = array( $package );
		$package_view              = PackagePagePresenter::plugin();
		$package_providers         = array( $this->list_provider() );
		$package_extension_rows    = array(
			'exact/exact.php' => array(
				'badges' => array(
					array(
						'label' => 'Release available',
						'tone'  => 'ok',
					),
				),
				'status' => 'Installed 1.0.0; latest <1.1.0>.',
			),
		);
		$package_extension_actions = array(
			'exact/exact.php' => array(
				'fixture:refresh' => array(
					'key'           => 'fixture:refresh',
					'label'         => 'Check published releases',
					'type'          => 'post',
					'url'           => 'https://example.test/wp-admin/admin-post.php',
					'hidden'        => array(
						'action'                   => 'fixture_refresh_release',
						'_wpnonce'                 => 'release-nonce',
						'expected_source_revision' => '2',
					),
					'disabled'      => false,
					'external'      => false,
					'described_by'  => '',
					'screen_reader' => '',
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$list_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Installed 1.0.0; latest &lt;1.1.0&gt;.', $list_html );
		self::assertStringNotContainsString( '<1.1.0>', $list_html );
		self::assertStringContainsString( 'name="expected_source_revision" value="2"', $list_html );
		self::assertSame( 0, substr_count( $list_html, 'button-update-package' ) );

		$package_provider_settings = array(
			'default_provider' => 'temporarily-offline',
			'providers'        => array( $this->edit_provider() ),
		);
		$package_extension_panels  = array( '<section><form method="POST"><input name="ran_booster_release_deployments[action]" value="return_to_branch"></form></section>' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'id="ran-booster-package-edit-form"', $edit_html );
		self::assertSame( 3, substr_count( $edit_html, '<form' ) );
		self::assertStringContainsString( 'value="unlink-plugin"', $edit_html );

		$package_source = array(
			'current'           => PackageSource::RELEASE_ASSET->value,
			'selected'          => PackageSource::BRANCH->value,
			'unavailable'       => false,
			'advanced_sections' => array( '<div><ul><!-- ran-booster:return-branch-webhook-readiness --></ul></div>' ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$switch_html = (string) ob_get_clean();
		self::assertStringContainsString( 'panel=repositories&amp;repository=stable-provider-id"', $switch_html );
		self::assertStringNotContainsString( 'repository_view', $switch_html );
	}

	/** @return array<string, mixed> */
	private function list_provider(): array {
		return array(
			'code'                  => 'temporarily-offline',
			'label'                 => 'Fixture provider',
			'available'             => true,
			'deploy'                => true,
			'default_credential_id' => '',
			'credential_profiles'   => array(
				array(
					'id'     => 'agency_profile',
					'label'  => 'Agency credential',
					'source' => 'file',
				),
			),
		);
	}

	/** @return array<string, mixed> */
	private function edit_provider(): array {
		return array(
			'code'                  => 'temporarily-offline',
			'label'                 => 'temporarily-offline',
			'owner_label'           => 'Owner',
			'repository_url_base'   => 'https://github.com/',
			'available'             => true,
			'browse'                => true,
			'deploy'                => true,
			'webhooks'              => true,
			'default_credential_id' => '',
			'credential_profiles'   => array(),
		);
	}

	private function attempt( int $id, string $state, ?string $resolved_ref, bool $resolved = false, ?string $outcome_code = null ): DeploymentAttempt {
		$terminal = in_array( $state, array( 'succeeded', 'failed', 'needs_attention' ), true );
		$outcome  = $outcome_code ?? match ( $state ) {
			'succeeded'       => 'deployed',
			'failed'          => 'preflight_failed',
			'needs_attention' => 'interrupted',
			default           => null,
		};
		$row = array_combine(
			array( 'id', 'correlation_id', 'source', 'operation', 'package_type', 'package_slug', 'package_source', 'package_source_revision', 'release_identity', 'provider', 'provider_repository_id', 'requested_ref', 'resolved_ref', 'delivery_id', 'delivery_digest', 'state', 'mutation_started_at', 'outcome_code', 'request_json', 'created_at', 'finished_at', 'resolved_at', 'resolved_by' ),
			array( $id, str_pad( dechex( $id ), 32, '0', STR_PAD_LEFT ), 'manual', 'update', 'plugin', 'exact', 'branch', 1, null, 'temporarily-offline', 'stable-provider-id', 'release', $resolved_ref, null, null, $state, null, $outcome, '{"repository":"owner/exact-repository","credential_id":"agency_profile","private":true,"configured_branch":"release","package_slug":"exact","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":1,"maximum_artifact_bytes":52428800}', '2026-07-19 00:00:00', $terminal ? '2026-07-19 00:00:00' : null, $resolved ? '2026-07-19 00:05:00' : null, $resolved ? 7 : null )
		);
		return DeploymentAttempt::from_database( $row );
	}

	private function package( bool $is_private = false, string $credential_id = '' ): AbstractPackage {
		$package = new class() extends AbstractPackage {
			public string $name = 'Exact package';
			public function get_identifier(): string {
				return 'exact/exact.php';
			}
			protected function runtime_slug(): string {
				return 'exact';
			}
		};
		$package->set_repository( new ManagedRepository( 'temporarily-offline', 'owner/exact-repository', 'stable-provider-id', 'release', $is_private, '' === $credential_id ? null : $credential_id ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		return $package;
	}
}
