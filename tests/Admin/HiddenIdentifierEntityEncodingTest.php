<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies hidden inputs and bulk checkboxes across package, provider, and
 * webhook administration views double-encode literal HTML entities so opaque
 * identifiers such as my-plugin/a&amp;b.php and repo&#65;id survive browser
 * HTML attribute parsing under WordPress's non-double-encoding esc_attr().
 */
final class HiddenIdentifierEntityEncodingTest extends TestCase {

	/** @return iterable<string, array{string, string}> */
	public static function entity_identifier_cases(): iterable {
		yield 'literal named entity plugin identifier and numeric entity repository id' => array(
			'my-plugin/a&amp;b.php',
			'repo&#65;id',
		);
		yield 'literal numeric entity plugin identifier and named entity repository id' => array(
			'my-plugin/a&#65;b.php',
			'repo&amp;id',
		);
		yield 'combined quotes, entities, and angle brackets' => array(
			"my-plugin/a&amp;\"'&#65;<1>.php",
			"repo\\<1> 'a' \"b\" &amp; &#65;",
		);
	}

	/**
	 * Renders all 12 hidden-identifier surfaces inside an isolated PHP
	 * subprocess using WordPress-faithful esc_attr() (double_encode = false)
	 * and verifies every value survives DOMDocument HTML parsing intact.
	 */
	#[DataProvider( 'entity_identifier_cases' )]
	public function test_hidden_identifier_surfaces_preserve_literal_html_entities_under_wordpress_faithful_esc_attr(
		string $identifier,
		string $repository_id
	): void {
		$repo_root = dirname( __DIR__, 2 );
		$probe     = <<<'PHP'
<?php
declare(strict_types=1);

$repo_root     = $argv[1];
$identifier    = $argv[2];
$repository_id = $argv[3];

require_once $repo_root . '/vendor/autoload.php';
require_once $repo_root . '/tests/Support/WPError.php';
require_once $repo_root . '/tests/Support/PackageSourceGateWordPressFunctions.php';

// Real WordPress esc_attr() calls _wp_specialchars(..., ENT_QUOTES, false, false) with double_encode = false.
function esc_attr( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}

// Real WordPress wp_unslash() strips one layer of magic-quote slashes.
function wp_unslash( mixed $value ): mixed {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}

require_once $repo_root . '/tests/Support/WordPressTestStubs.php';

$GLOBALS['ran_booster_package_view_multisite']           = false;
$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
$GLOBALS['ran_booster_bulk_active_plugins']              = array();
$GLOBALS['ran_booster_test_capabilities']                = array(
	'manage_options'         => true,
	'update_plugins'         => true,
	'update_themes'          => true,
	'activate_plugins'       => true,
	'activate_plugin'        => true,
	'deactivate_plugin'      => true,
	'manage_network_plugins' => true,
	'switch_themes'          => true,
	'manage_network_themes'  => true,
);

$providers = array(
	'default_provider' => 'gh',
	'providers'        => array(
		array(
			'code'                                   => 'gh',
			'label'                                  => 'GitHub',
			'owner_label'                            => 'Owner',
			'repository_url_base'                    => 'https://github.com/',
			'credentials_url'                        => 'admin.php?page=ran-booster&tab=gh&view=credentials',
			'available'                              => true,
			'browse'                                 => true,
			'list_branches'                          => true,
			'credentialed_public_browse'             => false,
			'provider_default_public_lookup_profile' => false,
			'deploy'                                 => true,
			'webhooks'                               => true,
			'default_credential_id'                  => '',
			'public_lookup'                          => null,
			'credential_profiles'                    => array(),
		),
	),
);

$package_view = \RAN\Admin\PackagePagePresenter::plugin();
$package      = \RAN\Plugin::from_wp_array(
	$identifier,
	array_fill_keys(
		array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ),
		''
	) + array(
		'Name'    => 'Example Plugin',
		'Network' => false,
	)
);
$package->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/example', $repository_id, 'main' ) );
$package->set_adoption_token( 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );
$package->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::MANUAL );

// 1. views/packages/recovery.php (damaged + unregistered)
$render_recovery = static function ( string $state ) use ( $repo_root, $package_view, $identifier, $repository_id ): string {
	$recovery_identifier   = $identifier;
	$recovery_name         = 'Example Plugin';
	$recovery_state        = $state;
	$recovery_reason       = 'Saved settings are invalid.';
	$recovery_blocker      = null;
	$recovery_confirmation = array(
		'id'               => '1',
		'package'          => $identifier,
		'type'             => 1,
		'adoption_token'   => 'gh:' . $repository_id . ':11111111-1111-4111-8111-111111111111',
		'source'           => 'branch',
		'digest'           => 'digest-' . $repository_id,
		'installed_digest' => 'installed-' . $repository_id,
		'folder_absent'    => false,
	);
	$messages              = array();
	ob_start();
	require $repo_root . '/views/packages/recovery.php';
	return (string) ob_get_clean();
};
$recovery_damaged_html      = $render_recovery( 'damaged' );
$recovery_unregistered_html = $render_recovery( 'unregistered' );

// 2. views/packages/expected-package.php
$expected_package_html = ( static function () use ( $repo_root, $package ): string {
	ob_start();
	require $repo_root . '/views/packages/expected-package.php';
	return (string) ob_get_clean();
} )();

// 3. views/packages/edit.php
$edit_html = ( static function () use ( $repo_root, $package_view, $package, $providers ): string {
	$edit                      = $package_view->edit( $package, $providers, null, $package->get_source()->value );
	$package_provider_settings = $edit['package_provider_settings'];
	$package_branch_readiness  = $edit['package_branch_readiness'];
	$package_extension_panels  = $edit['package_extension_panels'];
	$package_source            = $edit['package_source'];
	$package_paused            = $edit['package_paused'];
	$package_edit_projection   = $edit['package_edit_projection'];
	$package_working_copy      = false;
	$package_confirm_action    = null;
	ob_start();
	require $repo_root . '/views/packages/edit.php';
	return (string) ob_get_clean();
} )();

// 4. views/packages/danger-zone.php
$danger_zone_html = ( static function () use ( $repo_root, $package_view, $package, $identifier ): string {
	$identifier_value    = $identifier;
	$package_danger_open = true;
	ob_start();
	require $repo_root . '/views/packages/danger-zone.php';
	return (string) ob_get_clean();
} )();

// 5. views/packages/index.php
$index_html = ( static function () use ( $repo_root, $package_view, $package, $providers ): string {
	$packages          = array( $package );
	$package_providers = $providers['providers'];
	ob_start();
	require $repo_root . '/views/packages/index.php';
	return (string) ob_get_clean();
} )();

// 6. views/packages/branch-readiness.php
$branch_readiness_html = ( static function () use ( $repo_root, $package_view, $identifier, $repository_id ): string {
	$is_package_edit              = true;
	$identifier_value             = $identifier;
	$provider_code                = 'gh';
	$provider_repository_id       = $repository_id;
	$repository_value             = 'owner/example';
	$branch_value                 = 'main';
	$deployment_policy            = 'manual';
	$stored_deployment_policy     = 'manual';
	$provider_webhook_available   = true;
	$package_branch_readiness     = array(
		'repository' => array(
			'repository_id'         => $repository_id,
			'reason_codes'          => array(),
			'local_secret_coverage' => 'none',
		),
		'site'       => array(
			'status'       => 'ready',
			'reason_codes' => array(),
		),
	);
	$repository_branch_check_args = array(
		'check_repo' => $repository_id,
	);
	$package_return_args          = array(
		'return_id' => $identifier,
	);
	ob_start();
	require $repo_root . '/views/packages/branch-readiness.php';
	return (string) ob_get_clean();
} )();

// 7. views/packages/confirm-action.php
$packages_confirm_html = ( static function () use ( $repo_root, $identifier, $repository_id ): string {
	$package_confirm_action = array(
		'kind'          => 'change-release-channel',
		'heading'       => 'Confirm action',
		'descriptions'  => array( 'Confirm package change.' ),
		'confirm_label' => 'Continue',
		'cancel_url'    => 'admin.php?page=ran-booster-plugins',
		'form_action'   => 'admin.php?page=ran-booster-plugins',
		'hidden_fields' => array(
			'ran_booster[expected_identifier]'    => $identifier,
			'ran_booster[provider_repository_id]' => $repository_id,
		),
	);
	ob_start();
	require $repo_root . '/views/packages/confirm-action.php';
	return (string) ob_get_clean();
} )();

// 8. views/provider/confirm-action.php
$provider_confirm_html = ( static function () use ( $repo_root, $identifier, $repository_id ): string {
	$confirm_action       = array(
		'kind'          => 'delete-webhook',
		'heading'       => 'Confirm provider action',
		'descriptions'  => array( 'Confirm deletion.' ),
		'packages'      => array(),
		'can_confirm'   => true,
		'confirm_label' => 'Delete',
		'cancel_url'    => 'admin.php?page=ran-booster',
		'form_action'   => 'admin.php?page=ran-booster',
		'nonce_action'  => 'confirm-provider-action',
		'hidden_fields' => array(
			'repository_id'      => $repository_id,
			'package_identifier' => $identifier,
		),
	);
	$package_type_labels  = array(
		'plugin' => 'Plugin',
		'theme'  => 'Theme',
	);
	$is_repository_detail = false;
	$provider_is_card     = false;
	ob_start();
	require $repo_root . '/views/provider/confirm-action.php';
	return (string) ob_get_clean();
} )();

// 9. views/provider/modals.php (return_relink + return_connect)
$render_modal = static function ( string $relink, string $connect ) use ( $repo_root ): string {
	$provider                = array(
		'code'             => 'gh',
		'label'            => 'GitHub',
		'credential_kinds' => array(
			array(
				'code'               => 'pat',
				'label'              => 'Personal access token',
				'secret_label'       => 'Token',
				'secret_placeholder' => 'Paste token',
				'fields'             => array(),
			),
		),
		'webhook_scopes'   => array(),
	);
	$credential_form         = array(
		'open'              => true,
		'draft'             => false,
		'id'                => '',
		'label'             => '',
		'kind'              => 'pat',
		'expires_on'        => '',
		'provider_max'      => '',
		'self_destruct'     => false,
		'require_secret'    => true,
		'configuration'     => array(),
		'field_errors'      => array(),
		'return_page'       => 'ran-booster-plugins',
		'return_repository' => 'owner/example',
		'return_relink'     => $relink,
		'return_connect'    => $connect,
	);
	$has_credential_settings = true;
	$has_webhook_settings    = false;
	$webhook_profiles        = array();
	$credentials_url         = 'admin.php?page=ran-booster&tab=gh&view=credentials';
	ob_start();
	require $repo_root . '/views/provider/modals.php';
	return (string) ob_get_clean();
};
$modals_relink_html  = $render_modal( $identifier, '' );
$modals_connect_html = $render_modal( '', $identifier );

// 10. RAN/Admin/WebhookManagement/views/panel.php (form + cleanup)
$render_webhook_panel = static function ( string $part ) use ( $repo_root, $repository_id ): string {
	$panel_part = $part;
	$model      = array(
		'disabled'                    => false,
		'file_mods_disabled'          => false,
		'webhook_profile_disabled'    => false,
		'result'                      => null,
		'webhooks_url'                => null,
		'form_action'                 => 'https://example.test/wp-admin/admin-post.php',
		'admin_action'                => 'ran_booster_repository_webhook_management',
		'provider_code'               => 'gh',
		'provider_label'              => 'GitHub',
		'repository_id'               => $repository_id,
		'management_credential_id'    => 'cred-1',
		'return_url'                  => 'https://example.test/wp-admin/admin.php?page=ran-booster',
		'credentials_url'             => 'https://example.test/wp-admin/admin.php?page=ran-booster&view=credentials',
		'secrets_url'                 => 'https://example.test/wp-admin/admin.php?page=ran-booster&view=secrets',
		'credential_choices'          => array(),
		'webhook_profile_id'          => '',
		'webhook_profile_placeholder' => 'Choose a webhook secret',
		'webhook_profile_choices'     => array(),
		'action_help'                 => null,
		'operations'                  => array(),
	);
	$form_attributes        = '';
	$site_notice_id         = '';
	$manual_setup_available = false;
	$manual_disabled_reason = '';
	$credential_error       = '';
	ob_start();
	require $repo_root . '/RAN/Admin/WebhookManagement/views/panel.php';
	return (string) ob_get_clean();
};
$webhook_panel_form_html    = $render_webhook_panel( 'form' );
$webhook_panel_cleanup_html = $render_webhook_panel( 'cleanup' );

// 11. RAN/Admin/Component/AdminActionRenderer.php
$admin_action_renderer_html = ( static function () use ( $identifier, $repository_id ): string {
	ob_start();
	( new \RAN\Admin\Component\AdminActionRenderer() )->render(
		array(
			array(
				'type'          => 'post',
				'url'           => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
				'label'         => 'Run action',
				'disabled'      => false,
				'described_by'  => '',
				'screen_reader' => '',
				'hidden'        => array(
					'package'       => $identifier,
					'repository_id' => $repository_id,
				),
			),
		)
	);
	return (string) ob_get_clean();
} )();

// 12. RAN/Admin/Component/RepositoryDetailRenderer.php
$repository_detail_renderer_html = ( static function () use ( $identifier, $repository_id ): string {
	$row = array(
		'repository'            => 'owner/example',
		'repository_url'        => 'https://github.com/owner/example',
		'source_label'          => 'Branch',
		'source_key'            => 'branch',
		'local_secret_coverage' => 'repository',
		'verified_push_at'      => null,
		'package_summaries'     => array(),
		'details'               => array(),
		'actions'               => array(
			array(
				'key'          => 'custom:provider-post',
				'type'         => 'post',
				'url'          => 'https://example.test/wp-admin/admin-post.php',
				'label'        => 'Sync repository',
				'disabled'     => false,
				'described_by' => '',
				'hidden'       => array(
					'package'       => $identifier,
					'repository_id' => $repository_id,
				),
			),
		),
	);
	ob_start();
	( new \RAN\Admin\Component\RepositoryDetailRenderer() )->render( $row, 'GitHub', 'https://example.test/activity', true, '', null );
	return (string) ob_get_clean();
} )();

echo json_encode(
	array(
		'esc_attr_sample'            => esc_attr( 'my-plugin/a&amp;b.php' ),
		'recovery_damaged'           => $recovery_damaged_html,
		'recovery_unregistered'      => $recovery_unregistered_html,
		'expected_package'           => $expected_package_html,
		'edit'                       => $edit_html,
		'danger_zone'                => $danger_zone_html,
		'index'                      => $index_html,
		'branch_readiness'           => $branch_readiness_html,
		'packages_confirm'           => $packages_confirm_html,
		'provider_confirm'           => $provider_confirm_html,
		'modals_relink'              => $modals_relink_html,
		'modals_connect'             => $modals_connect_html,
		'webhook_panel_form'         => $webhook_panel_form_html,
		'webhook_panel_cleanup'      => $webhook_panel_cleanup_html,
		'admin_action_renderer'      => $admin_action_renderer_html,
		'repository_detail_renderer' => $repository_detail_renderer_html,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$result = $this->run_probe( $probe, array( $repo_root, $identifier, $repository_id ) );

		// Confirm the subprocess esc_attr() faithfully models WordPress double_encode = false.
		self::assertSame( 'my-plugin/a&amp;b.php', $result['esc_attr_sample'] );

		$adoption_token = 'gh:' . $repository_id . ':11111111-1111-4111-8111-111111111111';

		// 1. recovery.php (damaged & unregistered)
		$this->assert_input_round_trip( (string) $result['recovery_damaged'], '//input[@type="hidden" and @name="ran_booster[identifier]"]', $identifier );
		$this->assert_input_round_trip( (string) $result['recovery_damaged'], '//input[@type="hidden" and @name="ran_booster[adoption_token]"]', $adoption_token );
		$this->assert_input_round_trip( (string) $result['recovery_damaged'], '//input[@type="hidden" and @name="ran_booster[digest]"]', 'digest-' . $repository_id );
		$this->assert_input_round_trip( (string) $result['recovery_damaged'], '//input[@type="hidden" and @name="ran_booster[installed_digest]"]', 'installed-' . $repository_id );

		$this->assert_input_round_trip( (string) $result['recovery_unregistered'], '//input[@type="hidden" and @name="ran_booster[identifier]"]', $identifier );
		$this->assert_input_round_trip( (string) $result['recovery_unregistered'], '//input[@type="hidden" and @name="ran_booster[adoption_token]"]', $adoption_token );
		$this->assert_input_round_trip( (string) $result['recovery_unregistered'], '//input[@type="hidden" and @name="ran_booster[digest]"]', 'digest-' . $repository_id );

		// 2. expected-package.php
		$this->assert_input_round_trip( (string) $result['expected_package'], '//input[@type="hidden" and @name="ran_booster[expected_provider_repository_id]"]', $repository_id );
		$this->assert_input_round_trip( (string) $result['expected_package'], '//input[@type="hidden" and @name="ran_booster[expected_adoption_token]"]', 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );

		// 3. edit.php (identifier + included expected-package.php)
		$this->assert_input_round_trip( (string) $result['edit'], '//input[@type="hidden" and @name="ran_booster[file]"]', $identifier, 3 );
		$this->assert_input_round_trip( (string) $result['edit'], '//input[@type="hidden" and @name="ran_booster[expected_provider_repository_id]"]', $repository_id );

		// 4. danger-zone.php (unlink + unlink-delete forms)
		$this->assert_input_round_trip( (string) $result['danger_zone'], '//input[@type="hidden" and @name="ran_booster[file]"]', $identifier, 2 );

		// 5. index.php (bulk checkbox + row reinstall hidden identifier + included expected-package.php)
		$this->assert_input_round_trip( (string) $result['index'], '//input[@type="checkbox" and @name="ran_booster[identifiers][]"]', $identifier );
		$this->assert_input_round_trip( (string) $result['index'], '//input[@type="hidden" and @name="ran_booster[file]"]', $identifier );
		$this->assert_input_round_trip( (string) $result['index'], '//input[@type="hidden" and @name="ran_booster[expected_provider_repository_id]"]', $repository_id );

		// 6. branch-readiness.php (GET form hidden inputs)
		$this->assert_input_round_trip( (string) $result['branch_readiness'], '//input[@type="hidden" and @name="package"]', $identifier );
		$this->assert_input_round_trip( (string) $result['branch_readiness'], '//input[@type="hidden" and @name="check_repo"]', $repository_id );
		$this->assert_input_round_trip( (string) $result['branch_readiness'], '//input[@type="hidden" and @name="return_id"]', $identifier );

		// 7. views/packages/confirm-action.php
		$this->assert_input_round_trip( (string) $result['packages_confirm'], '//input[@type="hidden" and @name="ran_booster[expected_identifier]"]', $identifier );
		$this->assert_input_round_trip( (string) $result['packages_confirm'], '//input[@type="hidden" and @name="ran_booster[provider_repository_id]"]', $repository_id );

		// 8. views/provider/confirm-action.php
		$this->assert_input_round_trip( (string) $result['provider_confirm'], '//input[@type="hidden" and @name="repository_id"]', $repository_id );
		$this->assert_input_round_trip( (string) $result['provider_confirm'], '//input[@type="hidden" and @name="package_identifier"]', $identifier );

		// 9. views/provider/modals.php
		$this->assert_input_round_trip( (string) $result['modals_relink'], '//input[@type="hidden" and @name="ran_booster[return_relink]"]', $identifier );
		$this->assert_input_round_trip( (string) $result['modals_connect'], '//input[@type="hidden" and @name="ran_booster[return_connect]"]', $identifier );

		// 10. RAN/Admin/WebhookManagement/views/panel.php
		$this->assert_input_round_trip( (string) $result['webhook_panel_form'], '//input[@type="hidden" and @name="repository_id"]', $repository_id );
		$this->assert_input_round_trip( (string) $result['webhook_panel_cleanup'], '//input[@type="hidden" and @name="repository_id"]', $repository_id );

		// 11. RAN/Admin/Component/AdminActionRenderer.php
		$this->assert_input_round_trip( (string) $result['admin_action_renderer'], '//input[@type="hidden" and @name="package"]', $identifier );
		$this->assert_input_round_trip( (string) $result['admin_action_renderer'], '//input[@type="hidden" and @name="repository_id"]', $repository_id );

		// 12. RAN/Admin/Component/RepositoryDetailRenderer.php
		$this->assert_input_round_trip( (string) $result['repository_detail_renderer'], '//input[@type="hidden" and @name="package"]', $identifier );
		$this->assert_input_round_trip( (string) $result['repository_detail_renderer'], '//input[@type="hidden" and @name="repository_id"]', $repository_id );
	}

	/** @return iterable<string, array{'damaged'|'unregistered', string, string}> */
	public static function recovery_nonce_round_trip_cases(): iterable {
		yield 'damaged plugin with literal &amp; identifier' => array(
			'damaged',
			'my-plugin/a&amp;b.php',
			'my-plugin/a&b.php',
		);
		yield 'unregistered plugin with literal &amp; identifier' => array(
			'unregistered',
			'my-plugin/a&amp;b.php',
			'my-plugin/a&b.php',
		);
		yield 'damaged plugin with literal &#65; identifier' => array(
			'damaged',
			'my-plugin/repo&#65;id.php',
			'my-plugin/repoAid.php',
		);
		yield 'unregistered plugin with literal &#65; identifier' => array(
			'unregistered',
			'my-plugin/repo&#65;id.php',
			'my-plugin/repoAid.php',
		);
	}

	/**
	 * Verifies that submitting the DOMDocument-parsed recovery form through
	 * PackageAdminController passes check_admin_referer() nonce verification
	 * for identifiers containing literal HTML entities (and would fail if
	 * browser HTML parsing decoded the entity).
	 *
	 * @param 'damaged'|'unregistered' $state
	 */
	#[DataProvider( 'recovery_nonce_round_trip_cases' )]
	public function test_recovery_form_post_nonce_verification_succeeds_for_entity_like_identifier(
		string $state,
		string $identifier,
		string $decoded_identifier
	): void {
		$repo_root = dirname( __DIR__, 2 );
		$probe     = <<<'PHP'
<?php
declare(strict_types=1);

$repo_root          = $argv[1];
$state              = $argv[2];
$identifier         = $argv[3];
$decoded_identifier = $argv[4];

require_once $repo_root . '/vendor/autoload.php';
require_once $repo_root . '/tests/Support/WPError.php';
require_once $repo_root . '/tests/Support/PackageSourceGateWordPressFunctions.php';

// Real WordPress esc_attr() does not double-encode HTML entities.
function esc_attr( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}

function wp_unslash( mixed $value ): mixed {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_create_nonce( string $action ): string {
	return 'wp-nonce-' . hash( 'sha256', $action );
}

function wp_nonce_field( string|int $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
	unset( $referer );
	$field = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( (string) $action ) ) . '">';
	if ( $display ) {
		echo $field;
	}

	return $field;
}

function wp_verify_nonce( string $nonce, string $action ): int|false {
	return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
}

$GLOBALS['ran_booster_verified_nonce_actions'] = array();
function check_admin_referer( string $action ): int {
	$nonce = is_string( $_REQUEST['_wpnonce'] ?? null ) ? wp_unslash( $_REQUEST['_wpnonce'] ) : '';
	if ( 1 !== wp_verify_nonce( $nonce, $action ) ) {
		throw new RuntimeException( 'Nonce verification failed for action: ' . $action );
	}
	$GLOBALS['ran_booster_verified_nonce_actions'][] = $action;

	return 1;
}

function wp_die( string $message = '' ): never {
	throw new RuntimeException( 'wp_die: ' . $message );
}

require_once $repo_root . '/tests/Support/WordPressTestStubs.php';

$GLOBALS['ran_booster_package_view_multisite']           = false;
$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
$GLOBALS['ran_booster_test_capabilities']                = array(
	'manage_options' => true,
	'update_plugins' => true,
);

$package_view          = \RAN\Admin\PackagePagePresenter::plugin();
$recovery_identifier   = $identifier;
$recovery_name         = 'Example Plugin';
$recovery_state        = $state;
$recovery_reason       = 'Saved settings are invalid.';
$recovery_blocker      = null;
$recovery_confirmation = array(
	'id'               => '1',
	'package'          => $identifier,
	'type'             => 1,
	'adoption_token'   => 'gh:repo&#65;id:11111111-1111-4111-8111-111111111111',
	'source'           => 'branch',
	'digest'           => 'digest-sha256',
	'installed_digest' => 'installed-sha256',
	'folder_absent'    => false,
);
$messages              = array();

ob_start();
require $repo_root . '/views/packages/recovery.php';
$html = (string) ob_get_clean();

// Parse the rendered form exactly as a browser HTML parser does.
$document = new DOMDocument();
$previous = libxml_use_internal_errors( true );
$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
libxml_clear_errors();
libxml_use_internal_errors( $previous );

$xpath     = new DOMXPath( $document );
$form_data = array();
$nonce     = '';
foreach ( $xpath->query( '//form//input[@type="hidden"]' ) ?: array() as $input ) {
	if ( ! $input instanceof DOMElement ) {
		continue;
	}
	$name  = $input->getAttribute( 'name' );
	$value = $input->getAttribute( 'value' );
	if ( '_wpnonce' === $name ) {
		$nonce = $value;
	} elseif ( 1 === preg_match( '/\Aran_booster\[([^\]]+)\]\z/', $name, $matches ) ) {
		$form_data[ $matches[1] ] = $value;
	}
}

// Simulate WordPress magic quotes on incoming POST/REQUEST payloads.
$_REQUEST['_wpnonce'] = addslashes( $nonce );
$slashed_request      = array_map( 'addslashes', $form_data );
// Leave confirm_package_removal unchecked so PackageAdminController checks the
// exact recovery nonce first and then stops cleanly before attempting removal.
$slashed_request['confirm_package_removal'] = '0';

$failure_codes = array();
$dashboard     = new class( $failure_codes ) extends \RAN\Dashboard {
	/** @var list<string> */
	public array $codes;

	/** @param list<string> $codes */
	public function __construct( array &$codes ) {
		$this->codes = &$codes;
	}

	/** @param array<string, mixed> $context */
	public function add_failure_message( $message, \Throwable $failure, array $context = array() ): void {
		$this->codes[] = ( $message instanceof \WP_Error ? $message->get_error_code() : 'error' ) . ':' . $failure->getMessage();
	}
};

$controller = new \RAN\Admin\PackageAdminController();
$controller->manage( $dashboard, $form_data['action'], $slashed_request, true );

// Prove that a browser-decoded identifier (what esc_attr() produces) would fail nonce verification.
$decoded_action = 'unregistered' === $state
	? \RAN\Admin\PackageAdminController::unregistered_recovery_action( 'plugin', $decoded_identifier, $recovery_confirmation['adoption_token'], $recovery_confirmation['digest'] )
	: \RAN\Admin\PackageAdminController::recovery_action( 'plugin', $decoded_identifier, $recovery_confirmation['adoption_token'], $recovery_confirmation['digest'], $recovery_confirmation['installed_digest'] );

echo json_encode(
	array(
		'parsed_identifier'        => $form_data['identifier'] ?? null,
		'parsed_adoption_token'    => $form_data['adoption_token'] ?? null,
		'verified_nonce_actions'   => $GLOBALS['ran_booster_verified_nonce_actions'],
		'decoded_identifier_valid' => false !== wp_verify_nonce( $nonce, $decoded_action ),
		'failure_codes'            => $failure_codes,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$result = $this->run_probe( $probe, array( $repo_root, $state, $identifier, $decoded_identifier ) );

		self::assertSame( $identifier, $result['parsed_identifier'] );
		self::assertSame( 'gh:repo&#65;id:11111111-1111-4111-8111-111111111111', $result['parsed_adoption_token'] );
		self::assertCount( 1, $result['verified_nonce_actions'], 'Recovery POST must pass check_admin_referer() with the verbatim entity-like identifier.' );
		self::assertFalse( $result['decoded_identifier_valid'], 'Decoding the literal entity must invalidate the recovery nonce.' );
		self::assertSame(
			array( 'ran_booster_recovery_failed:Confirm that Booster should stop managing this exact package.' ),
			$result['failure_codes']
		);
	}

	/**
	 * @param list<string> $arguments
	 * @return array<string, mixed>
	 */
	private function run_probe( string $probe, array $arguments ): array {
		$repo_root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_attr() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array_merge(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', substr( $probe, strlen( "<?php\n" ) ), '--' ),
				$arguments
			),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), (string) $stderr );

		$decoded = json_decode( (string) $stdout, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );

		return $decoded;
	}

	private function assert_input_round_trip( string $html, string $query, string $expected_value, int $expected_count = 1 ): void {
		$xpath = $this->xpath( $html );
		$nodes = $xpath->query( $query );
		self::assertNotFalse( $nodes );
		self::assertSame( $expected_count, $nodes->length, 'Unexpected node count for ' . $query );

		foreach ( $nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			self::assertSame( $expected_value, $node->getAttribute( 'value' ), 'Browser-parsed attribute value mismatch for ' . $query );
		}

		$double_encoded = htmlspecialchars( $expected_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
		self::assertStringContainsString( 'value="' . $double_encoded . '"', $html );
		if ( str_contains( $expected_value, '&' ) || str_contains( $expected_value, '<' ) ) {
			self::assertStringNotContainsString( 'value="' . $expected_value . '"', $html );
		}
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $document );
	}
}
