<?php
/**
 * Security, capability, escaping, nonce, and fail-closed contracts for Branch readiness views.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentPolicy;
use RAN\Tests\Support\AssertsNoPhpWarnings;

/** Contracts for capability gating, escaping, nonces, repo-identity blocking, and evidence precedence in Branch readiness. */
final class PackageBranchReadinessViewTest extends TestCase {
	use AssertsNoPhpWarnings;

	public function test_missing_or_conflicting_identity_and_missing_edit_context_fail_closed(): void {
		$no_id = self::render_readiness( array_combine( array( 'provider_repository_id', 'package_branch_readiness' ), array( '', self::json_row( '{"site":{"status":"ready","reason_codes":[]},"repository":{"reason_codes":["repository_identity_unavailable"],"local_secret_coverage":"unknown"}}' ) ) ) );
		self::assertStringContainsString( 'disabled aria-disabled="true">Manage webhooks</button>', $no_id );
		self::assertStringNotContainsString( 'panel=repositories', $no_id );

		$conflict = self::render_readiness( array_combine( array( 'provider_repository_id', 'package_branch_readiness' ), array( '1315521150', self::json_row( '{"site":{"status":"ready","reason_codes":[]},"repository":{"reason_codes":["repository_identity_conflict"],"local_secret_coverage":"unknown"}}' ) ) ) );
		self::assertStringNotContainsString( 'panel=repositories', $conflict );
		self::assertStringContainsString( 'disabled aria-disabled="true">Manage webhooks</button>', $conflict );

		// Missing $is_package_edit defaults to non-editable with zero PHP warnings.
		$buffer_level = ob_get_level();
		try {
			$non_edit = self::assert_no_php_warnings(
				static function (): string {
					$provider_code              = 'gh';
					$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
					$provider_webhook_available = true;
					$branch_value               = 'main';
					$deployment_policy          = DeploymentPolicy::MANUAL->value;
					$package_mutation_available = true;
					$package_branch_readiness   = self::json_row( '{"site":{"status":"ready","reason_codes":[]},"repository":{"reason_codes":["repository_identity_unavailable"],"local_secret_coverage":"unknown"}}' );
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
					return (string) ob_get_clean();
				}
			);
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
		}
		self::assertStringNotContainsString( '>Check now</button>', $non_edit );
		self::assertStringContainsString( 'disabled aria-disabled="true">Manage webhooks</button>', $non_edit );
	}

	public function test_escapes_conflict_names_renamed_repos_credential_labels_and_translated_badges(): void {
		$GLOBALS['ran_booster_package_view_translations']['ran-booster']['Needs attention'] = 'Attention & "review"';
		try {
			$html = self::render_readiness(
				array(
					'deployment_policy'                   => DeploymentPolicy::AUTOMATIC->value,
					'repository_confirm_result'           => array_combine( array( 'outcome', 'repository' ), array( 'renamed', 'owner/new<name>' ) ),
					'repository_branch_check_outcome'     => 'credential_rejected',
					'saved_branch_check_credential_label' => 'Deploy <PAT>',
					'saved_update_credential_label'       => 'Deploy <PAT>',
					'package_branch_readiness'            => self::json_row( '{"site":{"status":"ready","reason_codes":[]},"repository":{"reason_codes":["repository_identity_conflict"],"local_secret_coverage":"none"},"identity_conflicts":[{"display_name":"Other <Plugin>","settings_url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=other%2Fother.php"}]}' ),
				)
			);
		} finally {
			unset( $GLOBALS['ran_booster_package_view_translations'] );
		}

		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=other%2Fother.php"', $html );
		self::assertStringContainsString( 'Other &lt;Plugin&gt;', $html );
		self::assertStringContainsString( 'owner/new&lt;name&gt;', $html );
		self::assertStringContainsString( 'Deploy &lt;PAT&gt;', $html );
		self::assertStringContainsString( 'Attention &amp; &quot;review&quot;', $html );
		self::assertStringNotContainsString( 'Other <Plugin>', $html );
		self::assertStringNotContainsString( 'owner/new<name>', $html );
		self::assertStringNotContainsString( 'Deploy <PAT>', $html );

		$non_cred = self::render_readiness(
			array(
				'repository_branch_check_outcome'          => 'rate_limited',
				'saved_branch_check_credential_label'      => 'Deploy <PAT>',
				'direct_filesystem_warning'                => self::json_row( '{"key":"fs","label":"Direct filesystem","state":"is-warning","message":"FS warning","fix_url":"https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting","fix_label":"Review setup"}' ),
				'package_branch_check_evidence_projection' => self::json_row( '{"stored_outcome":null,"replay_superseded":false,"result_outcome":null,"verified":false,"known_message":"Known <check> status.","list_message":null,"checked_at":null,"branch_checked_ts":null,"evidence_date_line":null,"notice_outcome":null}' ),
			)
		);
		self::assertStringNotContainsString( 'Deploy', $non_cred );
		self::assertStringContainsString( 'Known &lt;check&gt; status.', $non_cred );
		self::assertStringNotContainsString( '<check>', $non_cred );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting"', $non_cred );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42"', $non_cred );
	}

	public function test_check_now_form_carries_nonce_and_gates_save_and_check_by_capability(): void {
		$prev = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			foreach ( array(
				array( 'plugin', 'update_plugins' ),
				array( 'theme', 'update_themes' ),
			) as [ $type, $cap ] ) {
				$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', $cap ), true );
				$editable                                 = self::render_readiness( array(), $type );
				self::assertStringContainsString( 'name="ran_booster_repository_branch_check" value="0123456789abcdef"', $editable );
				self::assertStringContainsString( 'name="_ran_booster_repository_branch_nonce" value="check-nonce"', $editable );
				self::assertStringContainsString( 'data-ran-booster-save-and-check', $editable );
				self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $editable );
				self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-package-mutation-error"', $editable );
				self::assertStringContainsString( 'hx-get="/wp-admin/admin.php"', $editable );
				self::assertStringContainsString( 'hx-target="#wpbody-content" hx-select="#wpbody-content" hx-swap="outerHTML show:none" hx-sync="this:drop"', $editable );
				self::assertStringNotContainsString( 'data-ran-booster-submit-busy>', $editable );
				self::assertStringNotContainsString( '<form method="post"', $editable );

				$GLOBALS['ran_booster_test_capabilities'][ $cap ] = false;
				$readonly = self::render_readiness( array(), $type );
				self::assertStringContainsString( '>Check now</button>', $readonly );
				self::assertStringNotContainsString( 'data-ran-booster-save-and-check', $readonly );
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev;
			}
		}
	}

	public function test_standalone_branch_check_emits_single_feedback_item_for_verified_and_repository_changed_outcomes(): void {
		$verified = self::render_readiness(
			array(
				'repository_branch_check_outcome' => 'verified',
				'repository_confirm_result'       => array( 'outcome' => 'current' ),
			)
		);
		self::assertStringContainsString( 'data-feedback-key="package_branch_check_verified" data-intent="success" role="status">Branch check complete. The saved branch is accessible.</div>', $verified );
		self::assertSame( 1, substr_count( $verified, 'data-feedback-key=' ) );

		$changed = self::render_readiness(
			array(
				'repository_branch_check_outcome' => 'repository_changed',
				'repository_confirm_result'       => self::json_row( '{"outcome":"different","repository":"owner/example","repository_id":"999"}' ),
			)
		);
		self::assertStringContainsString( 'id="ran-booster-repository-confirm-result"', $changed );
		self::assertStringContainsString( 'data-feedback-key="package_branch_check"', $changed );
		self::assertStringContainsString( 'data-feedback-summary="Branch check needs attention."', $changed );
		self::assertSame( 1, substr_count( $changed, 'data-feedback-key=' ) );

		$replayed = self::render_readiness(
			array(
				'repository_branch_check_outcome'  => 'verified',
				'repository_branch_check_replayed' => true,
			)
		);
		self::assertStringNotContainsString( 'data-feedback-key=', $replayed );

		$save_landing = self::render_readiness(
			array(
				'is_save_landing'                 => true,
				'repository_branch_check_outcome' => 'verified',
			)
		);
		self::assertStringNotContainsString( 'data-feedback-key=', $save_landing );
	}

	public function test_refused_branch_invalid_date_dst_overlap_and_superseded_replay_stay_accurate(): void {
		$refused = self::render_readiness( array_combine( array( 'branch_value', 'saved_branch_value' ), array( 'gone', 'main' ) ) );
		self::assertStringContainsString( '<code>main</code>', $refused );
		self::assertStringNotContainsString( 'gone', $refused );

		$invalid_date = self::render_readiness(
			array(
				'saved_branch_check_uses_credential' => false,
				'repository_branch_check_evidence'   => array_combine( array( 'outcome', 'checked_at' ), array( 'not_found_or_no_access', 'not-a-date' ) ),
			)
		);
		self::assertStringNotContainsString( 'not-a-date', $invalid_date );
		self::assertStringNotContainsString( 'selected credential', $invalid_date );

		$dst = self::render_readiness(
			array(
				'repository_branch_check_evidence' => self::json_row( '{"outcome":"verified","checked_at":"2026-10-25T00:45:00Z","update_attempt":{"outcome":"credential_rejected","at":"2026-10-25 01:15:00","earliest_at":"2026-10-25T00:15:00Z"}}' ),
			)
		);
		self::assertStringContainsString( 'Booster reached it at the last check.', $dst );

		$superseded = self::render_readiness(
			array(
				'repository_branch_check_outcome'     => 'credential_rejected',
				'repository_branch_check_replayed'    => true,
				'repository_branch_check_replayed_at' => '2026-11-21T10:00:00Z',
				'saved_branch_check_credential_label' => 'Deploy PAT',
				'repository_branch_check_evidence'    => self::json_row( '{"outcome":"verified","checked_at":"2026-11-21T10:10:00Z"}' ),
			)
		);
		self::assertStringContainsString( 'Booster reached it at the last check.', $superseded );
		self::assertStringNotContainsString( 'rejected the credential', $superseded );
		self::assertStringNotContainsString( 'data-ran-booster-repository-branch-check', $superseded );
	}

	public function test_branch_reinstall_blocks_only_on_different_confirm_or_persisted_repository_changed(): void {
		$render = static function ( ?string $outcome, ?array $evidence, ?array $confirm, array $reasons = array() ): string {
			$package_mutation_available       = true;
			$package_source_choices           = array( 'branch' => self::json_row( '{"heading":"Branch","description":"Branch.","url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins","disabled":false,"hydrated":true,"client_hydratable":false}' ) );
			$package_source_mode              = 'edit';
			$package_field_layout             = 'grid';
			$package_source_view              = 'branch';
			$show_branch_settings             = true;
			$show_branch_operations           = true;
			$release_managed                  = false;
			$branch_read_only                 = false;
			$branch_value                     = 'main';
			$subdirectory_value               = '';
			$package_advanced_sections        = array();
			$package_advanced_summary         = 'Branch';
			$package_advanced_open            = false;
			$package_repository_ready         = true;
			$package_source                   = array();
			$provider_code                    = 'gh';
			$settings_url                     = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
			$provider_webhook_available       = true;
			$deployment_policy                = DeploymentPolicy::MANUAL->value;
			$provider_repository_id           = '1315521150';
			$repository_value                 = 'owner/example';
			$repository_branch_check_outcome  = $outcome;
			$repository_branch_check_evidence = $evidence;
			$repository_confirm_result        = $confirm;
			$package_branch_readiness         = array(
				'site'       => array_combine( array( 'status', 'reason_codes' ), array( 'ready', array() ) ),
				'repository' => array_combine( array( 'repository_id', 'reason_codes' ), array( array() === $reasons ? '1315521150' : null, $reasons ) ),
			);
			[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
			return (string) ob_get_clean();
		};

		$live = $render( 'repository_changed', self::json_row( '{"outcome":"repository_changed","checked_at":"2026-11-21T10:00:00Z"}' ), self::json_row( '{"outcome":"different","repository":"owner/example","repository_id":"999"}' ) );
		self::assertStringContainsString( 'data-ran-booster-repository-changed="1"', $live );
		self::assertStringContainsString( 'aria-describedby="ran-booster-repository-confirm-result"', $live );
		self::assertMatchesRegularExpression( '/<button\b[^>]*\bdisabled\b[^>]*\bdata-ran-booster-settings-reinstall\b/s', $live );

		$persisted = $render( null, self::json_row( '{"outcome":"repository_changed","checked_at":"2026-11-21T10:00:00Z"}' ), null );
		self::assertStringContainsString( 'data-ran-booster-repository-changed="1"', $persisted );
		self::assertStringContainsString( 'aria-describedby="ran-booster-branch-saved-repository-status"', $persisted );

		foreach ( array(
			array( null, null, null, array( 'repository_identity_conflict' ) ),
			array( 'verified', null, array( 'outcome' => 'current' ), array( 'repository_identity_conflict' ) ),
			array( 'verified', null, array_combine( array( 'outcome', 'repository' ), array( 'renamed', 'owner/renamed' ) ), array( 'repository_identity_conflict' ) ),
		) as $allowed_args ) {
			$allowed = $render( $allowed_args[0], $allowed_args[1], $allowed_args[2], $allowed_args[3] );
			self::assertStringNotContainsString( 'data-ran-booster-repository-changed="1"', $allowed );
			self::assertStringContainsString( 'data-update-can-run="1"', $allowed );
		}
	}

	/** @return iterable<string, array{string, string}> */
	public static function readopt_types(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php' );
		yield 'theme'  => array( 'theme', 'example' );
	}

	#[DataProvider( 'readopt_types' )]
	public function test_readopt_shortcut_requires_all_three_capabilities_and_danger_zone_pins_hidden_input( string $type, string $identifier ): void {
		$prev        = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$update_cap  = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$install_cap = 'plugin' === $type ? 'install_plugins' : 'install_themes';
		$different   = array( 'repository_confirm_result' => self::json_row( '{"outcome":"different","repository":"owner/booster-fixture","repository_id":"999"}' ) );
		try {
			$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', $update_cap, $install_cap ), true );
			$ok                                       = self::render_readiness( $different, $type );
			self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's&amp;package=' . rawurlencode( $identifier ) . '&amp;readopt=1#ran-booster-danger-zone"', $ok );
			self::assertStringContainsString( 'data-ran-booster-readopt-shortcut', $ok );

			foreach ( array( 'manage_options', $update_cap, $install_cap ) as $missing ) {
				$GLOBALS['ran_booster_test_capabilities'] = array_combine(
					array( 'manage_options', $update_cap, $install_cap ),
					array( 'manage_options' !== $missing, $update_cap !== $missing, $install_cap !== $missing )
				);
				self::assertStringNotContainsString( 'data-ran-booster-readopt-shortcut', self::render_readiness( $different, $type ), $missing );
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev;
			}
		}

		if ( 'plugin' === $type ) {
			/** @var array{Name:string,PluginURI:string,Version:string,Description:string,Author:string,AuthorURI:string,TextDomain:string,DomainPath:string,Network:bool,Title:string,AuthorName:string} $wp_data */
			$wp_data = self::json_row( '{"Name":"Example","PluginURI":"","Version":"1.0.0","Description":"","Author":"","AuthorURI":"","TextDomain":"","DomainPath":"","Network":false,"Title":"Example","AuthorName":""}' );
			$package = \RAN\Plugin::from_wp_array( $identifier, $wp_data );
			$package->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/example', 'R_1', 'main' ) );
			$package->set_adoption_token( 'gh:R_1:11111111-1111-4111-8111-111111111111' );
			$package_view        = \RAN\Admin\PackagePagePresenter::plugin();
			$identifier_value    = $identifier;
			$package_danger_open = false;
			$package_readopt     = false;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
			self::assertStringContainsString( '<input type="hidden" name="ran_booster[readopt]" value="0" data-ran-booster-readopt-input disabled>', (string) ob_get_clean() );
			$package_readopt = true;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
			self::assertStringContainsString( '<input type="hidden" name="ran_booster[readopt]" value="1" data-ran-booster-readopt-input>', (string) ob_get_clean() );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_non_direct_fs_method_and_retained_receiver_links_respect_capabilities_and_multisite(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress FS_METHOD constant.
		define( 'FS_METHOD', 'ssh2' );

		$with_cap = self::render_readiness();
		self::assertStringContainsString( 'data-ran-booster-readiness-warning="direct_filesystem_unavailable"', $with_cap );
		self::assertStringContainsString( 'Open Diagnostics</a>', $with_cap );
		self::assertStringNotContainsString( 'direct_filesystem_unavailable', self::render_readiness( array( 'branch_readiness_webhook_rows_only' => true ) ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$no_cap = self::render_readiness();
			self::assertStringContainsString( 'FS_METHOD is set to ssh2', $no_cap );
			self::assertStringNotContainsString( 'Open Diagnostics', $no_cap );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}

		$GLOBALS['ran_booster_package_view_multisite']            = true;
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = true;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array_fill_keys( array( 'manage_options', 'manage_sites' ), true );
		$GLOBALS['ran_booster_webhook_display_test_blog_id']      = 7;
		try {
			$ms = self::render_readiness(
				array(
					'package_branch_readiness' => self::json_row( '{"retained":true,"site":{"status":"blocked","reason_codes":["callback_requires_public_https"]},"repository":{"repository_id":"repo-42","reason_codes":[],"local_secret_coverage":"none"}}' ),
				)
			);
			self::assertStringContainsString( 'network/site-info.php?id=7', $ms );
			self::assertStringContainsString( 'wp-admin/network/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42', $ms );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_webhook_display_test_multisite'], $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_blog_id'] );
		}
	}

	/** @return array<string, mixed> */
	private static function json_row( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/** @param array<string, mixed> $overrides */
	private static function render_readiness( array $overrides = array(), string $type = 'plugin' ): string {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's&package=example';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$stored_deployment_policy   = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$provider_repository_id     = 'repo-42';
		$repository_value           = 'owner/example';
		$package_branch_readiness   = self::json_row( '{"site":{"status":"ready","reason_codes":[]},"repository":{"repository_id":"repo-42","repository":"owner/example","status":"ready","reason_codes":[],"local_secret_coverage":"repository"}}' );
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings( $type );
		foreach ( $overrides as $name => $value ) {
			${$name} = $value;
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		return (string) ob_get_clean();
	}

	/** @return array{\RAN\Admin\PackagePagePresenter, string, array{ran_booster_repository_branch_check: string, _ran_booster_repository_branch_nonce: string}} */
	private static function check_branch_bindings( string $type = 'plugin' ): array {
		return array(
			'plugin' === $type ? \RAN\Admin\PackagePagePresenter::plugin() : \RAN\Admin\PackagePagePresenter::theme(),
			'plugin' === $type ? 'example/example.php' : 'example',
			array_combine( array( 'ran_booster_repository_branch_check', '_ran_booster_repository_branch_nonce' ), array( '0123456789abcdef', 'check-nonce' ) ),
		);
	}
}
