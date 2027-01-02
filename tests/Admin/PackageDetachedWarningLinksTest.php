<?php
/**
 * Focused contracts for Batch 2 (#1117) actionable warning and notice links across package screens.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\BulkPackageResult;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Tests\Support\AssertsMarkupStrings;

/** Verifies single-link discipline, capability gating, multisite URLs, and escaping for package warning links. */
final class PackageDetachedWarningLinksTest extends TestCase {
	use AssertsMarkupStrings;

	private const ADMIN   = 'https://example.test/wp-admin/';
	private const NETWORK = 'https://example.test/wp-admin/network/';

	#[After]
	protected function reset_environment(): void {
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_webhook_display_test_multisite']
		);
		PackageAdminController::record_branch_field_result( 'edit:plugin', null );
	}

	#[DataProvider( 'unreadable_intro_cases' )]
	public function test_unreadable_package_list_intro_links_troubleshooting_inline_with_capability_gate(
		bool $can_manage,
		bool $multisite,
		string $expected_fragment,
		bool $expect_link
	): void {
		$this->set_env( array( 'manage_options' => $can_manage ), $multisite );
		$package_providers        = array();
		$package_view             = PackagePagePresenter::plugin();
		$packages                 = array();
		$package_list_unavailable = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( $expected_fragment, $html );
		self::assertStringNotContainsString( 'Open Troubleshooting', $html );
		if ( ! $expect_link ) {
			self::assertStringNotContainsString( 'tab=troubleshooting', $html );
		}
	}

	/** @return iterable<string, array{bool, bool, string, bool}> */
	public static function unreadable_intro_cases(): iterable {
		yield 'authorized single-site' => array( true, false, 'Review <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting">Troubleshooting</a> before making management changes.', true );
		yield 'authorized multisite' => array( true, true, 'Review <a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting">Troubleshooting</a> before making management changes.', true );
		yield 'unauthorized plain text' => array( false, false, 'Review Troubleshooting before making management changes.', false );
	}

	#[DataProvider( 'mutable_release_warning_cases' )]
	public function test_non_github_mutable_release_warning_gates_settings_link_across_surfaces(
		string $provider,
		bool $can_manage,
		bool $multisite,
		?string $expected_href
	): void {
		$this->set_env( array( 'manage_options' => $can_manage ), $multisite );
		$warning = PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, false, false, '1.2.0', $provider );
		self::assertIsArray( $warning );
		self::assertSame( 'Automatic won\'t install 1.2.0: the release isn\'t immutable.', $warning['message'] );
		self::assertSame( $expected_href ?? '', $warning['docs_url'] );

		// Edit policy field view.
		$deployment_policy          = DeploymentPolicy::AUTOMATIC->value;
		$provider_code              = $provider;
		$provider_webhook_available = true;
		$package_automation_source  = 'release_asset';
		$package_operation_layout   = true;
		$edit_projection            = array( 'release_not_immutable_warning' => $warning );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$edit_html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $edit_html );
		if ( null !== $expected_href ) {
			self::assertStringContainsString( 'href="' . $expected_href . '"', $edit_html );
		} else {
			self::assert_omits_all( $edit_html, array( 'Mutable release auto-update setting', 'page=ran-booster-settings' ) );
		}

		// Create policy field view.
		unset( $edit_projection, $package_automation_source );
		$package_policy_source_toggle       = true;
		$provider_options                   = array( array( 'code' => $provider ) );
		$allow_mutable_release_auto_updates = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$create_html = (string) ob_get_clean();
		if ( 'bb' === $provider && ! $can_manage ) {
			self::assert_omits_all( $create_html, array( 'data-ran-booster-mutable-settings-url', 'Mutable release auto-update setting', 'page=ran-booster-settings' ) );
		} elseif ( 'bb' === $provider ) {
			self::assertStringContainsString( 'data-ran-booster-mutable-settings-url="' . $expected_href . '"', $create_html );
		}

		// List view row.
		$package           = $this->make_package( $provider, PackageSource::RELEASE_ASSET );
		$package_providers = array( $this->provider_row( $provider ) );
		$package_view      = PackagePagePresenter::plugin();
		$packages          = array( $package );
		$package_rows      = array(
			$package->get_identifier() => PackageStatusProjection::list_row(
				$package,
				$package_view,
				$package_providers[0],
				array(),
				array(),
				array(
					'publication_immutable' => false,
					'provenance_verified'   => false,
					'version'               => '1.2.0',
				),
				array(),
				false,
				false,
				false,
				null,
				null,
				array(),
				$can_manage
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$list_html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $list_html );
		if ( null !== $expected_href ) {
			self::assertStringContainsString( 'href="' . $expected_href . '"', $list_html );
		} else {
			self::assert_omits_all( $list_html, array( 'Mutable release auto-update setting', 'page=ran-booster-settings' ) );
		}
	}

	/** @return iterable<string, array{string, bool, bool, ?string}> */
	public static function mutable_release_warning_cases(): iterable {
		yield 'bitbucket authorized single-site' => array( 'bb', true, false, self::ADMIN . 'admin.php?page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates' );
		yield 'bitbucket authorized multisite' => array( 'bb', true, true, self::NETWORK . 'admin.php?page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates' );
		yield 'bitbucket unauthorized omits link' => array( 'bb', false, false, null );
		yield 'github unauthorized keeps public docs link' => array( 'gh', false, false, PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL );
	}

	#[DataProvider( 'reinstall_needs_attention_cases' )]
	public function test_edit_reinstall_needs_attention_keeps_tooltip_and_renders_visible_linked_sentence(
		bool $can_manage,
		bool $multisite,
		bool $with_attempt,
		string $expected_description
	): void {
		$this->set_env( array( 'manage_options' => $can_manage ), $multisite );
		$package = $this->make_package( 'gh', PackageSource::BRANCH );
		$attempt = $with_attempt ? $this->needs_attention_attempt( 42, 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4' ) : null;
		$edit    = PackageStatusProjection::edit(
			$package,
			PackagePagePresenter::plugin(),
			array( 'providers' => array( $this->provider_row( 'gh' ) ) ),
			null,
			array(
				'choices'           => array(),
				'advanced_sections' => array(),
			),
			false,
			array(),
			null,
			null,
			false,
			$attempt
		);

		$reinstall_eligibility      = $with_attempt
			? $edit['reinstall_eligibility']
			: array(
				'needs_attention' => true,
				'in_progress'     => false,
			);
		$package_source_mode        = 'edit';
		$release_managed            = false;
		$show_branch_operations     = true;
		$package_mutation_available = true;
		$package_advanced_sections  = array();
		$package_source_view        = 'branch';
		$package_view               = PackagePagePresenter::plugin();
		$identifier_value           = $package->get_identifier();
		$provider_code              = 'gh';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$settings_url               = $edit['settings_url'];
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$saved_branch_value         = 'main';
		$subdirectory_value         = '';
		$package_branch_readiness   = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
		$html = (string) ob_get_clean();

		// Disabled button retains plain tooltip text and aria-describedby.
		self::assertStringContainsString( 'title="Review the prior deployment in Activity before reinstalling."', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-reinstall-reason"', $html );
		self::assertStringContainsString( '<span id="ran-booster-reinstall-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>Review the prior deployment in Activity before reinstalling.</span>', $html );
		// Visible description paragraph in Update source card matches capability and destination.
		self::assertStringContainsString( 'data-ran-booster-reinstall-needs-attention-reason>' . $expected_description . '</p>', $html );
	}

	/** @return iterable<string, array{bool, bool, bool, string}> */
	public static function reinstall_needs_attention_cases(): iterable {
		$pkg_filter = rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'demo/demo.php' ) ) );
		yield 'attempt link single-site' => array( true, false, true, 'Review the prior deployment in <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=42&amp;reference=a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4">Activity</a> before reinstalling.' );
		yield 'attempt link multisite' => array( true, true, true, 'Review the prior deployment in <a href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=42&amp;reference=a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4">Activity</a> before reinstalling.' );
		yield 'package activity fallback when attempt absent' => array( true, false, false, 'Review the prior deployment in <a href="' . self::ADMIN . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . $pkg_filter . '">Activity</a> before reinstalling.' );
		yield 'unauthorized plain text' => array( false, false, true, 'Review the prior deployment in Activity before reinstalling.' );
	}

	/** @param array<string, bool> $caps */
	#[DataProvider( 'branch_check_notice_cases' )]
	public function test_branch_check_notice_html_links_actionable_failures_while_keeping_plain_sentences_plain(
		string $outcome,
		?string $label,
		string $provider,
		bool $provider_unavailable,
		array $caps,
		bool $multisite,
		string $expected_html
	): void {
		$this->set_env( $caps, $multisite );

		$plain = PackageAdminController::repository_branch_check_sentences( $outcome, $label );
		self::assertIsArray( $plain );
		self::assertStringNotContainsString( '<a ', implode( ' ', $plain ) );

		$html = PackageAdminController::repository_branch_check_notice_html( $outcome, $label, true, $provider, $provider_unavailable );
		self::assertSame( $expected_html, $html );

		// Render views/packages/branch-readiness.php directly to verify escaped HTML output without double-escaping anchors.
		$is_package_edit                     = true;
		$provider_code                       = $provider;
		$provider_webhook_available          = ! $provider_unavailable;
		$branch_value                        = 'main';
		$deployment_policy                   = DeploymentPolicy::MANUAL->value;
		$identifier_value                    = 'demo/demo.php';
		$package_view                        = PackagePagePresenter::plugin();
		$package_branch_readiness            = null;
		$repository_branch_check_outcome     = $outcome;
		$saved_branch_check_credential_label = $label;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$view_html = (string) ob_get_clean();
		self::assertStringContainsString( '<p data-ran-booster-ui-notice-primary>' . $expected_html . '</p>', $view_html );
	}

	/** @return iterable<string, array{string, ?string, string, bool, array<string, bool>, bool, string}> */
	public static function branch_check_notice_cases(): iterable {
		$gh_creds  = self::ADMIN . 'admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials';
		$net_creds = self::NETWORK . 'admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials';
		$storage   = self::ADMIN . 'admin.php?page=ran-booster-settings#ran-booster-storage';
		$ext_url   = self::ADMIN . 'admin.php?page=ran-booster-extensions';
		$all_caps  = self::caps( true, true, true );

		yield 'credential_rejected authorized escapes label' => array( 'credential_rejected', 'Deploy <PAT>', 'gh', false, $all_caps, false, 'The Git provider rejected the credential &quot;Deploy &lt;PAT&gt;&quot;. <a href="' . $gh_creds . '">Replace or update it</a>.' );
		yield 'credential_rejected missing activate_plugins stays plain' => array( 'credential_rejected', null, 'gh', false, self::caps( true, false, false ), false, 'The Git provider rejected the selected credential. Replace or update it.' );
		yield 'credential_expired multisite authorized' => array( 'credential_expired', null, 'gh', false, $all_caps, true, 'The selected credential has expired. <a href="' . $net_creds . '">Replace or update it</a>.' );
		yield 'access_denied authorized with label' => array( 'access_denied', 'CI Key', 'gh', false, $all_caps, false, 'The Git provider denied access for the credential &quot;CI Key&quot;. Check the <a href="' . $gh_creds . '">credential permissions</a> and repository access.' );
		yield 'access_denied unauthorized stays plain' => array( 'access_denied', null, 'gh', false, self::caps( false, false, false ), false, 'The Git provider denied access. Check the credential permissions and repository access.' );
		yield 'credential_unavailable unlabeled authorized' => array( 'credential_unavailable', null, 'gh', false, array( 'manage_options' => true ), false, 'Booster could not read the saved credential. Check <a href="' . $storage . '">Secure credential storage in Settings</a>, confirm the credential is still saved, then retry.' );
		yield 'credential_unavailable labeled authorized' => array( 'credential_unavailable', 'Deploy <PAT>', 'gh', false, array( 'manage_options' => true ), false, 'Booster could not read the saved credential &quot;Deploy &lt;PAT&gt;&quot;. Check <a href="' . $storage . '">Secure credential storage in Settings</a>, confirm the credential is still saved, then retry.' );
		yield 'credential_unavailable unauthorized stays plain' => array( 'credential_unavailable', null, 'gh', false, array( 'manage_options' => false ), false, 'Booster could not read the saved credential. Check Secure credential storage in Settings, confirm the credential is still saved, then retry.' );
		yield 'provider_unavailable catalogue links Extensions' => array( 'provider_unavailable', null, 'bb', true, array( 'manage_options' => true ), false, 'The saved <a href="' . $ext_url . '">Git provider</a> is unavailable, so Booster could not check the repository and branch.' );
		yield 'provider_unavailable third-party links Plugins single-site' => array( 'provider_unavailable', null, 'custom', true, self::caps( false, true, false ), false, 'The saved <a href="' . self::ADMIN . 'plugins.php">Git provider</a> is unavailable, so Booster could not check the repository and branch.' );
		yield 'provider_unavailable third-party links network Plugins multisite' => array( 'provider_unavailable', null, 'custom', true, self::caps( false, false, true ), true, 'The saved <a href="' . self::NETWORK . 'plugins.php">Git provider</a> is unavailable, so Booster could not check the repository and branch.' );
		yield 'provider_unavailable unauthorized stays plain' => array( 'provider_unavailable', null, 'custom', true, self::caps( false, false, false ), true, 'The saved Git provider is unavailable, so Booster could not check the repository and branch.' );
	}

	/** @param array<string, bool> $caps */
	#[DataProvider( 'branch_switch_blocker_cases' )]
	public function test_branch_switch_preflight_blockers_link_in_html_and_native_view_with_capability_gates(
		string $reason,
		string $message,
		array $caps,
		bool $multisite,
		string $expected_html
	): void {
		$this->set_env( $caps, $multisite );
		$data = array(
			'reason'  => $reason,
			'message' => $message,
		);
		self::assertSame( $expected_html, PackageAdminController::branch_switch_error_html( $data ) );

		PackageAdminController::record_branch_field_result(
			'edit:plugin',
			array(
				'mode'    => 'switch_error',
				'success' => false,
				'status'  => 409,
				'data'    => $data,
			)
		);
		$branch_value           = 'develop';
		$saved_branch_value     = 'main';
		$show_branch_operations = true;
		$package_source_mode    = 'edit';
		$package_view           = PackagePagePresenter::plugin();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/branch.php';
		$view_html = (string) ob_get_clean();
		self::assertStringContainsString( '<p data-ran-booster-branch-switch-error-message data-ran-booster-ui-notice-primary>' . $expected_html . '</p>', $view_html );
	}

	/** @return iterable<string, array{string, string, array<string, bool>, bool, string}> */
	public static function branch_switch_blocker_cases(): iterable {
		$paused   = 'Updates are paused by a site setting. No files can be changed until branch sources are resumed.';
		$provider = 'This Git provider does not support commit-pinned branch switching. Update the provider plugin to a compatible version and try again.';

		yield 'source_paused authorized single-site' => array( 'source_paused', $paused, array( 'manage_options' => true ), false, 'Updates are paused by a <a href="' . self::ADMIN . 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. No files can be changed until branch sources are resumed.' );
		yield 'source_paused authorized multisite' => array( 'source_paused', $paused, array( 'manage_options' => true ), true, 'Updates are paused by a <a href="' . self::NETWORK . 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. No files can be changed until branch sources are resumed.' );
		yield 'source_paused unauthorized stays plain' => array( 'source_paused', $paused, array( 'manage_options' => false ), false, $paused );
		yield 'provider_unavailable authorized single-site' => array( 'provider_unavailable', $provider, array( 'activate_plugins' => true ), false, 'This Git provider does not support commit-pinned branch switching. Update the <a href="' . self::ADMIN . 'plugins.php">provider plugin</a> to a compatible version and try again.' );
		yield 'provider_unavailable authorized multisite' => array( 'provider_unavailable', $provider, self::caps( false, false, true ), true, 'This Git provider does not support commit-pinned branch switching. Update the <a href="' . self::NETWORK . 'plugins.php">provider plugin</a> to a compatible version and try again.' );
		yield 'provider_unavailable unauthorized stays plain' => array( 'provider_unavailable', $provider, self::caps( false, false, false ), true, $provider );
		yield 'provider_unavailable unrelated copy stays plain' => array( 'provider_unavailable', 'The selected Git provider is not available.', array( 'activate_plugins' => true ), false, 'The selected Git provider is not available.' );
	}

	public function test_bulk_queue_runner_unavailable_notice_gates_view_activity_and_aligns_copy(): void {
		$controller = new PackageAdminController();
		$redirect   = $controller->bulk_redirect( 'plugin', BulkPackageResult::queue( 2, 2, array(), 'unavailable' ), array() );
		$parts      = wp_parse_url( $redirect );
		$previous   = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Restored in finally below.
		$captured   = array();
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Populates signed bulk redirect query parameters under test.
			parse_str( is_array( $parts ) ? (string) ( $parts['query'] ?? '' ) : '', $_GET );
			$controller->add_bulk_notice(
				new class() extends Dashboard {
					public function __construct() {}
				},
				'plugin',
				static function ( array $notice ) use ( &$captured ): void {
					$captured[] = $notice;
				}
			);
		} finally {
			$_GET = $previous;
		}
		self::assertCount( 1, $captured );
		$notice_text = (string) ( $captured[0]['message'] ?? '' );
		self::assertStringContainsString( 'WordPress could not schedule the deployment runner; request it in Activity.', $notice_text );
		self::assertStringNotContainsString( 'Open Troubleshooting', $notice_text );

		$messages = $captured;
		$this->set_env( array( 'manage_options' => true ), true );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		$authorized = (string) ob_get_clean();
		self::assertStringContainsString( 'href="' . self::NETWORK . 'admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">View activity</a>', $authorized );

		$this->set_env( array( 'manage_options' => false ), false );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		$unauthorized = (string) ob_get_clean();
		self::assertStringContainsString( 'request it in Activity.', $unauthorized );
		self::assert_omits_all( $unauthorized, array( 'View activity', 'tab=troubleshooting&amp;panel=activity' ) );
	}

	/** @return array<string, bool> */
	private static function caps( bool $manage, bool $activate, bool $network ): array {
		return array(
			'manage_options'         => $manage,
			'activate_plugins'       => $activate,
			'manage_network_plugins' => $network,
		);
	}

	/** @param array<string, bool> $caps */
	private function set_env( array $caps, bool $multisite ): void {
		$GLOBALS['ran_booster_test_capabilities']              = $caps;
		$GLOBALS['ran_booster_package_view_multisite']         = $multisite;
		$GLOBALS['ran_booster_webhook_display_test_multisite'] = $multisite;
	}

	private function make_package( string $provider, PackageSource $source ): AbstractPackage {
		$package = new class() extends AbstractPackage {
			public string $name = 'Demo Plugin';
			public function get_identifier(): string {
				return 'demo/demo.php';
			}
			protected function runtime_slug(): string {
				return 'demo';
			}
		};
		$package->set_repository( new ManagedRepository( $provider, 'owner/demo', 'repo-1', 'main', false, null ) );
		$package->set_source( $source, 1 );
		$package->set_deployment_policy( PackageSource::RELEASE_ASSET === $source ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::MANUAL );
		return $package;
	}

	/** @return array<string, mixed> */
	private function provider_row( string $code ): array {
		return array(
			'code'                  => $code,
			'label'                 => 'bb' === $code ? 'Bitbucket' : 'GitHub',
			'owner_label'           => 'Owner',
			'repository_url_base'   => 'https://example.test',
			'available'             => true,
			'browse'                => true,
			'deploy'                => true,
			'webhooks'              => true,
			'default_credential_id' => '',
			'credential_profiles'   => array(),
		);
	}

	private function needs_attention_attempt( int $id, string $correlation_id ): DeploymentAttempt {
		$row = array_combine(
			array( 'id', 'correlation_id', 'source', 'operation', 'package_type', 'package_slug', 'package_source', 'package_source_revision', 'release_identity', 'provider', 'provider_repository_id', 'requested_ref', 'resolved_ref', 'delivery_id', 'delivery_digest', 'state', 'mutation_started_at', 'outcome_code', 'request_json', 'created_at', 'finished_at', 'resolved_at', 'resolved_by' ),
			array( $id, $correlation_id, 'manual', 'update', 'plugin', 'demo', 'branch', 1, null, 'gh', 'repo-1', 'main', null, null, null, 'needs_attention', null, 'interrupted', '{"repository":"owner/demo","credential_id":null,"private":false,"configured_branch":"main","package_slug":"demo","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}', '2026-07-19 00:00:00', '2026-07-19 00:00:00', null, null )
		);
		return DeploymentAttempt::from_database( $row );
	}
}
