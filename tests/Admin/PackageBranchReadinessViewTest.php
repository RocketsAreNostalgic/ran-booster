<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentPolicy;

final class PackageBranchReadinessViewTest extends TestCase {

	#[DataProvider( 'source_settings_mode_provider' )]
	public function test_source_settings_only_render_branch_readiness_for_saved_packages( string $package_source_mode, bool $expects_readiness, string $package_type ): void {
		$package_mutation_available = true;
		$package_source_choices     = array(
			'branch' => array(
				'heading'           => 'Branch',
				'description'       => 'Deploy a saved repository branch.',
				'url'               => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
				'disabled'          => false,
				'hydrated'          => true,
				'client_hydratable' => false,
			),
		);
		$package_field_form         = 'edit' === $package_source_mode ? 'ran-booster-package-edit-form' : '';
		$package_field_layout       = 'grid';
		$package_source_view        = 'branch';
		$show_branch_settings       = true;
		$release_managed            = false;
		$branch_read_only           = false;
		$branch_value               = 'main';
		$subdirectory_value         = '';
		$package_advanced_sections  = array();
		$package_advanced_summary   = 'Branch · repository default';
		$package_advanced_open      = false;
		$package_repository_ready   = true;
		$package_source             = array();
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings( $package_type );

		if ( $expects_readiness ) {
			$provider_code                   = 'gh';
			$settings_url                    = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
			$provider_webhook_available      = true;
			$deployment_policy               = DeploymentPolicy::MANUAL->value;
			$package_branch_readiness        = null;
			$repository_branch_check_outcome = null;
		}

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
		$html = (string) ob_get_clean();

		if ( $expects_readiness ) {
			self::assertStringContainsString( 'id="ran-booster-branch-readiness"', $html );
			self::assertStringContainsString( '>Check now</button>', $html );
		} else {
			self::assertStringNotContainsString( 'id="ran-booster-branch-readiness"', $html );
			self::assertStringNotContainsString( '>Check now</button>', $html );
		}
	}

	/** @return array<string, array{string, bool, string}> */
	public static function source_settings_mode_provider(): array {
		return array(
			'new plugin'   => array( 'create', false, 'plugin' ),
			'saved plugin' => array( 'edit', true, 'plugin' ),
			'new theme'    => array( 'create', false, 'theme' ),
			'saved theme'  => array( 'edit', true, 'theme' ),
		);
	}

	public function test_view_reports_bounded_local_evidence_without_claiming_remote_webhook_state(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::AUTOMATIC->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'retained'             => false,
			'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
			'site'                 => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://site.example/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repository'           => array(
				'repository_id'         => 'repo-42',
				'repository'            => 'owner/example',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, '<span id="ran-booster-branch-readiness-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4">Branch readiness</span>' ) );
		self::assertStringContainsString( 'aria-labelledby="ran-booster-branch-readiness-heading"', $html );
		self::assertStringContainsString( 'Repository subdirectory', $html );
		self::assertStringContainsString( 'Repository root (no subdirectory).', $html );
		self::assertStringContainsString( 'Webhook health', $html );
		self::assertStringContainsString( 'Local webhook requirements are ready.', $html );
		self::assertStringContainsString( 'Manage webhooks', $html );
		self::assertStringContainsString( 'panel=repositories&amp;repository=repo-42"', $html );
		self::assertStringNotContainsString( 'repository_view', $html );
		self::assertStringNotContainsString( '#ran-booster-managed-webhook-repositories-heading', $html );
		self::assertStringNotContainsString( 'Remote webhook', $html );
		self::assertStringNotContainsString( 'Webhook secret', $html );
		self::assertStringNotContainsString( 'Webhook receiver', $html );
		self::assertStringNotContainsString( 'A repository-specific webhook secret is saved.', $html );
		self::assertStringNotContainsString( 'href="https://github.com/owner/example/settings/hooks"', $html );
		self::assertStringNotContainsString( 'Webhook secrets', $html );
		self::assertStringNotContainsString( 'Setup instructions', $html );
		self::assertStringNotContainsString( 'Booster Activity', $html );
		self::assertStringNotContainsString( 'ran-booster-readiness-actions__links', $html );
		self::assertStringContainsString( '>Manage webhooks</a>', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42"', $html );
		self::assertStringNotContainsString( 'repository=repo-42#', $html );
		$check_position  = strpos( $html, '>Check now</button>' );
		$manage_position = strrpos( $html, '>Manage webhooks</a>' );
		self::assertIsInt( $check_position );
		self::assertIsInt( $manage_position );
		self::assertTrue( $check_position < $manage_position );
		self::assertStringContainsString( '<span class="ran-booster-readiness-actions__end">', $html );
		self::assertStringNotContainsString( '>Confirm repository</button>', $html );
		self::assertStringNotContainsString( 'form="ran-booster-package-edit-form"', $html );
		self::assertStringNotContainsString( 'hx-post=', $html );
		self::assertStringNotContainsString( 'hx-get=', $html );
		self::assertStringNotContainsString( 'data-ran-booster-enhanced-mutation', $html );
		self::assertStringContainsString( 'id="ran-booster-repository-branch-check-error"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-error-target=', $html );
		self::assertStringNotContainsString( 'data-ran-booster-package-mutation', $html );
		self::assertStringNotContainsString( 'remote webhook is configured', strtolower( $html ) );
		self::assertStringNotContainsString( 'is-high-intent', $html );
	}

	public function test_missing_stable_repository_identity_does_not_provide_anavigable_webhook_route(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'reason_codes'          => array( 'repository_identity_unavailable' ),
				'local_secret_coverage' => 'unknown',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<button type="button" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" disabled aria-disabled="true">Manage webhooks</button>', $html );
		self::assertStringNotContainsString( 'href=', $html );
		self::assertStringNotContainsString( 'panel=repositories', $html );
	}

	public function test_missing_package_edit_context_defaults_to_non_editable_without_warnings(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$package_mutation_available = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'reason_codes'          => array( 'repository_identity_unavailable' ),
				'local_secret_coverage' => 'unknown',
			),
		);
		$buffer_level               = ob_get_level();

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test-only handler promotes render warnings to exceptions.
		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): never {
				throw new \ErrorException( $message, 0, $severity, $file, $line );
			}
		);

		try {
			$html = ( static function () use ( $provider_code, $settings_url, $provider_webhook_available, $branch_value, $deployment_policy, $package_mutation_available, $package_branch_readiness ): string {
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';

				return (string) ob_get_clean();
			} )();
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}

			restore_error_handler();
		}

		self::assertStringNotContainsString( '>Check now</button>', $html );
		self::assertStringContainsString( '<button type="button" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" disabled aria-disabled="true">Manage webhooks</button>', $html );
	}

	public function test_release_managed_branch_pane_retains_cleanup_without_branch_readiness_controls(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$package_mutation_available = true;
		$package_source_choices     = array(
			'branch' => array(
				'heading'           => 'Branch',
				'description'       => 'Deploy a saved repository branch.',
				'url'               => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
				'disabled'          => false,
				'hydrated'          => true,
				'client_hydratable' => false,
			),
		);
		$package_source_mode        = 'edit';
		$package_field_layout       = 'grid';
		$package_source_view        = 'branch';
		$show_branch_settings       = true;
		$release_managed            = true;
		$branch_read_only           = true;
		$branch_value               = 'main';
		$subdirectory_value         = '';
		$package_advanced_sections  = array(
			'<div class="ran-booster-release-return">Step 1 choose</div>',
		);
		$package_advanced_summary   = 'Published releases · Active';
		$package_advanced_open      = false;
		$package_repository_ready   = true;
		$package_source             = array();
		$package_view               = new class() {
			public function get_type(): string {
				return 'plugin';
			}
		};
		$package_branch_readiness   = array(
			'retained'   => true,
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id'         => '101',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
		$step_one_html = (string) ob_get_clean();

		// Step 1 on Releases packages hides both inactive Branch deployment settings and the nested Branch readiness disclosure (#1639).
		self::assertStringNotContainsString( 'Inactive Branch deployment settings', $step_one_html );
		self::assertStringNotContainsString( 'id="ran-booster-repository-branch"', $step_one_html );
		self::assertStringNotContainsString( 'id="ran-booster-repository-subdirectory"', $step_one_html );
		self::assertStringNotContainsString( 'ran-booster-branch-settings', $step_one_html );
		self::assertStringNotContainsString( 'id="ran-booster-branch-readiness"', $step_one_html );
		self::assertStringNotContainsString( 'Pushes are ignored while Releases is active.', $step_one_html );
		self::assertStringNotContainsString( '>Check now</button>', $step_one_html );

		// Step 2 confirmation receives the Webhook secret and Webhook receiver readiness rows inline without a nested disclosure (#1639).
		$package_advanced_sections = array(
			'<div class="ran-booster-switch-confirmation"><ul class="ran-booster-readiness-list"><!-- ran-booster:return-branch-webhook-readiness --></ul></div>',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
		$step_two_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'id="ran-booster-branch-readiness"', $step_two_html );
		self::assertStringNotContainsString( '<!-- ran-booster:return-branch-webhook-readiness -->', $step_two_html );
		self::assertStringContainsString( '<strong>Webhook secret</strong>', $step_two_html );
		self::assertStringContainsString( 'A repository-specific webhook secret is saved.', $step_two_html );
		self::assertStringContainsString( '<strong>Webhook receiver</strong>', $step_two_html );
		self::assertStringContainsString( 'Webhook receiver: this site has a public HTTPS address.', $step_two_html );
		self::assertStringNotContainsString( 'Pushes are ignored while Releases is active.', $step_two_html );
		self::assertStringNotContainsString( '>Manage webhooks</a>', $step_two_html );
		self::assertStringNotContainsString( '>Needs attention</span>', $step_two_html );
		self::assertStringNotContainsString( '>Check now</button>', $step_two_html );

		// Non-webhook providers omit webhook rows in Step 2 cleanly.
		$provider_webhook_available = false;
		$package_branch_readiness   = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
		$non_webhook_html = (string) ob_get_clean();
		self::assertStringNotContainsString( '<strong>Webhook secret</strong>', $non_webhook_html );
		self::assertStringNotContainsString( '<strong>Webhook receiver</strong>', $non_webhook_html );
		self::assertStringNotContainsString( '<!-- ran-booster:return-branch-webhook-readiness -->', $non_webhook_html );
	}

	#[DataProvider( 'subdirectory_checklist_provider' )]
	public function test_subdirectory_has_its_own_readiness_checklist_row( ?string $outcome, string $css_class, string $message ): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$saved_subdirectory_value   = 'packages/example';
		$package_mutation_available = true;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
			'site'                 => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository'           => array(
				'repository_id'         => 'repo-42',
				'repository'            => 'owner/example',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);
		if ( null !== $outcome ) {
			$repository_branch_check_outcome = $outcome;
		}

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item ' . $css_class . '">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Repository subdirectory<\/strong>/s', $html );
		self::assertStringContainsString( $message, $html );
	}

	/** @return array<string, array{string|null, string, string}> */
	public static function subdirectory_checklist_provider(): array {
		return array(
			'not checked'       => array( null, 'is-pending', 'The subdirectory <code>packages/example</code> will be checked when Booster prepares the deployment archive.' ),
			'deferred'          => array( 'subdirectory_deferred', 'is-pending', 'The subdirectory <code>packages/example</code> will be checked when Booster prepares the deployment archive.' ),
			'accessed'          => array( 'verified', 'is-ok', 'The subdirectory <code>packages/example</code> is accessible at this branch.' ),
			'not found'         => array( 'subdirectory_unavailable', 'is-warning', 'The subdirectory <code>packages/example</code> was not found at this branch.' ),
			'check unavailable' => array( 'subdirectory_unverified', 'is-warning', 'The subdirectory <code>packages/example</code> could not be checked.' ),
		);
	}

	public function test_site_readiness_does_not_mislabel_avalid_repository_identity(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
			'site'                 => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'callback_requires_public_https' ),
				'callback_url' => 'http://localhost/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repository'           => array(
				'repository_id'         => 'repo-42',
				'repository'            => 'owner/example',
				'status'                => 'blocked',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'none',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<strong>Saved repository</strong>', $html );
		self::assertStringContainsString( 'This package tracks the branch <code>main</code>. Booster hasn&#039;t checked it yet.', $html );
		self::assertStringContainsString( '<strong>Webhook health</strong>', $html );
		self::assertStringContainsString( 'Local <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42">webhook requirements</a> need attention.', $html );
		self::assertStringContainsString( 'Manage webhooks', $html );
		self::assertStringNotContainsString( 'Review WordPress URLs', $html );
		self::assertStringNotContainsString( 'Webhook secrets', $html );
		self::assertStringNotContainsString( 'The local webhook endpoint needs attention.', $html );
		self::assertStringNotContainsString( 'GitHub', $html );
	}

	public function test_saved_branch_uses_local_identity_evidence_without_claiming_branch_readiness(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'test';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id'         => 'repo-42',
				'repository'            => 'owner/example',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Saved repository', $html );
		self::assertStringContainsString( 'This package tracks the branch <code>test</code>. Booster hasn&#039;t checked it yet.', $html );
		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-pending">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringNotContainsString( 'test is ready', $html );
		self::assertStringNotContainsString( 'ready for manual deployments', strtolower( $html ) );
	}

	public function test_a_published_releases_package_has_no_green_tick_for_a_branch_that_was_not_checked(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$release_managed            = true;
		$package_current_source     = 'release_asset';
		$package_source_view        = 'branch';
		$provider_repository_id     = 'repo-42';
		$repository_value           = 'owner/example';
		$package_branch_readiness   = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-pending">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\\/path>)+<\\/svg>\s*<strong>Saved repository<\\/strong>/s', $html );
		self::assertStringContainsString( 'This package tracks the branch <code>main</code>. Booster hasn&#039;t checked it yet.', $html );
		self::assertStringContainsString( 'panel=repositories&amp;repository=repo-42"', $html );
		self::assertStringContainsString( 'Pushes are ignored while Releases is active.', $html );
		self::assertStringContainsString( '>Manage webhooks</a>', $html );
		self::assertStringNotContainsString( 'Manage webhooks</button>', $html );
	}

	public function test_branch_package_uses_its_persisted_identity_when_readiness_omits_it(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$provider_repository_id     = '1315521150';
		$repository_value           = 'owner/booster-fixture-plugin';
		$release_managed            = false;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository'            => 'owner/booster-fixture-plugin',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'unknown',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'panel=repositories&amp;repository=1315521150"', $html );
		self::assertStringContainsString( '>Manage webhooks</a>', $html );
	}

	public function test_branch_package_does_not_use_persisted_identity_when_readiness_reports_aconflict(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$provider_repository_id     = '1315521150';
		$repository_value           = 'owner/booster-fixture-plugin';
		$release_managed            = false;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository'            => 'owner/booster-fixture-plugin',
				'reason_codes'          => array( 'repository_identity_conflict' ),
				'local_secret_coverage' => 'unknown',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'panel=repositories', $html );
		self::assertStringContainsString( '<button type="button" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" disabled aria-disabled="true">Manage webhooks</button>', $html );
	}

	/** @return iterable<string, array{string, list<array{display_name: string, settings_url: string}>, string}> */
	public static function identity_states(): iterable {
		$other = array(
			'display_name' => 'Other <Plugin>',
			'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=other%2Fother.php',
		);
		yield 'missing id' => array( '', array(), 'No repository ID is saved for this package. To record one, stop managing it and connect it again.' );
		yield 'one other package' => array( '1315521150', array( $other ), '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=other%2Fother.php">Other &lt;Plugin&gt;</a> records a different name or ID for this repository. Use Check now.' );
		yield 'two other packages' => array(
			'1315521150',
			array(
				$other,
				array(
					'display_name' => 'Theme',
					'settings_url' => 'https://example.test/t',
				),
			),
			'</a>, <a href="https://example.test/t">Theme</a> record a different name or ID for this repository. Use Check now.',
		);
		yield 'others not found' => array( '1315521150', array(), 'Other packages record a different name or ID for this repository. Use Check now.' );
	}

	/** @param list<array{display_name: string, settings_url: string}> $identity_conflicts */
	#[DataProvider( 'identity_states' )]
	public function test_identity_problems_say_why_and_direct_operators_to_check_now( string $provider_repository_id, array $identity_conflicts, string $message ): void {
		$provider_code              = 'gh';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$repository_value           = 'owner/booster-fixture-plugin';
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'               => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository'         => array(
				'repository'            => 'owner/booster-fixture-plugin',
				'reason_codes'          => array( '' === $provider_repository_id ? 'repository_identity_unavailable' : 'repository_identity_conflict' ),
				'local_secret_coverage' => 'unknown',
			),
			'identity_conflicts' => $identity_conflicts,
		);
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( $message, $html );
		self::assertStringNotContainsString( 'needs one stable Git provider identity', $html );
		self::assertStringNotContainsString( 'panel=repositories', $html );
		self::assertStringNotContainsString( '>Confirm repository</button>', $html );
		self::assertStringNotContainsString( 'ran_booster_repository_confirm', $html );
		self::assertGreaterThan( strpos( $html, '</ul>' ), strpos( $html, '>Check now</button>' ) );
		self::assertLessThan( strpos( $html, '>Manage webhooks</button>' ), strpos( $html, '>Check now</button>' ) );
	}

	public function test_branch_readiness_footer_places_check_now_and_checked_time_at_start_and_manage_webhooks_at_end(): void {
		$provider_code                    = 'gh';
		$provider_webhook_available       = true;
		$branch_value                     = 'main';
		$deployment_policy                = DeploymentPolicy::MANUAL->value;
		$provider_repository_id           = '1315521150';
		$repository_value                 = 'owner/booster-fixture-plugin';
		$is_package_edit                  = true;
		$repository_branch_check_evidence = array(
			'outcome'    => 'verified',
			'checked_at' => '2026-11-21T10:00:00Z',
		);
		$package_branch_readiness         = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id'         => '1315521150',
				'repository'            => 'owner/booster-fixture-plugin',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		$check_pos  = strpos( $html, '>Check now</button>' );
		$meta_pos   = strpos( $html, '<span class="ran-booster-readiness-actions__meta">Checked <time datetime="2026-11-21T10:00:00Z">' );
		$end_pos    = strpos( $html, '<span class="ran-booster-readiness-actions__end">' );
		$manage_pos = strpos( $html, '>Manage webhooks</a>' );
		self::assertIsInt( $check_pos );
		self::assertIsInt( $meta_pos );
		self::assertIsInt( $end_pos );
		self::assertIsInt( $manage_pos );
		self::assertLessThan( $meta_pos, $check_pos );
		self::assertLessThan( $end_pos, $meta_pos );
		self::assertLessThan( $manage_pos, $end_pos );
		self::assertStringNotContainsString( '>Confirm repository</button>', $html );
		self::assertStringNotContainsString( 'Last checked:', $html );

		// Without branch-check args (e.g. lacks manage_options), Check now is omitted while Manage webhooks stays at the end.
		$repository_branch_check_args = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$without_check = (string) ob_get_clean();

		self::assertStringNotContainsString( '>Check now</button>', $without_check );
		self::assertStringContainsString( '<span class="ran-booster-readiness-actions__end">', $without_check );
	}

	/** @return iterable<string, array{0: array<string, string>, 1: string, 2: string, 3?: string}> */
	public static function confirm_results(): iterable {
		yield 'current' => array( array( 'outcome' => 'current' ), 'success', 'The Git provider confirms this package&#039;s repository ID is current.' );
		yield 'renamed' => array(
			array(
				'outcome'    => 'renamed',
				'repository' => 'owner/new<name>',
			),
			'info',
			'The repository is now named <code>owner/new&lt;name&gt;</code>; save the package settings to record the new name.',
		);
		// A Disabled save keeps the stored name without asking the provider, so the advice turns updates on.
		yield 'renamed while Disabled' => array(
			array(
				'outcome'    => 'renamed',
				'repository' => 'owner/new<name>',
			),
			'info',
			'The repository is now named <code>owner/new&lt;name&gt;</code>. To record the new name, set Updates to Manual or Automatic and save the package settings.',
			DeploymentPolicy::DISABLED->value,
		);
		yield 'different' => array(
			array(
				'outcome'       => 'different',
				'repository'    => 'owner/booster-fixture-plugin',
				'repository_id' => '999',
			),
			'warning',
			'The Git provider has a different repository at <code>owner/booster-fixture-plugin</code> (ID <code>999</code>) than the one this package records (ID <code>1315521150</code>). A repository created again under an old name may belong to someone else. To use it, stop managing this package and connect it again.',
		);
		yield 'unavailable' => array( array( 'outcome' => 'unavailable' ), 'error', 'Booster couldn&#039;t look the repository up on the Git provider. Try again later.' );
	}

	/** @param array<string, string> $result */
	#[DataProvider( 'confirm_results' )]
	public function test_confirm_repository_result_compares_the_saved_and_provider_ids( array $result, string $intent, string $message, string $stored_policy = 'manual' ): void {
		$repository_confirm_result  = $result;
		$stored_deployment_policy   = $stored_policy;
		$provider_code              = 'gh';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$provider_repository_id     = '1315521150';
		$repository_value           = 'owner/booster-fixture-plugin';
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository'            => 'owner/booster-fixture-plugin',
				'reason_codes'          => array( 'repository_identity_conflict' ),
				'local_secret_coverage' => 'unknown',
			),
		);
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div id="ran-booster-repository-confirm-result" class="notice notice-' . $intent . ' inline', $html );
		self::assertStringContainsString( 'role="status" tabindex="-1"', $html );
		self::assertStringContainsString( $message, $html );
		self::assertSame( 'renamed' === $result['outcome'] && 'disabled' !== $stored_policy, str_contains( $html, 'save the package settings to record the new name.' ) );
		self::assertStringNotContainsString( '<form method="post"', $html );
	}

	#[DataProvider( 'repository_branch_check_outcome_provider' )]
	public function test_saved_repository_state_reflects_the_explicit_remote_check( string $outcome, string $css_class, string $message ): void {
		$provider_code                   = 'gh';
		$settings_url                    = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available      = true;
		$branch_value                    = 'test';
		$deployment_policy               = DeploymentPolicy::MANUAL->value;
		$is_package_edit                 = true;
		$repository_branch_check_outcome = $outcome;
		$package_branch_readiness        = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item ' . $css_class . '">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringContainsString( $message, $html );
	}

	/** @param array{outcome: string, checked_at: string}|null $evidence */
	#[DataProvider( 'stored_check_result_provider' )]
	public function test_the_card_reports_the_last_stored_check_with_its_date( ?array $evidence, ?string $request_outcome, string $css_class, string $sentence, bool $shows_date, bool $provider_down = false ): void {
		$provider_unavailable             = $provider_down;
		$provider_code                    = 'gh';
		$provider_webhook_available       = true;
		$branch_value                     = 'main';
		$deployment_policy                = DeploymentPolicy::MANUAL->value;
		$is_package_edit                  = true;
		$repository_branch_check_evidence = $evidence;
		$repository_branch_check_outcome  = $request_outcome;
		$package_branch_readiness         = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item ' . $css_class . '">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringContainsString( 'This package tracks the branch <code>main</code>. ' . $sentence, $html );
		$expected_checked = 'Checked <time datetime="2026-11-21T10:00:00Z">' . \RAN\Admin\PackageStatusProjection::format_site_datetime( strtotime( '2026-11-21T10:00:00Z' ) ) . '</time>';
		self::assertSame( $shows_date, str_contains( $html, $expected_checked ) );
	}

	/** @return array<string, array{0: array{outcome: string, checked_at: string}|null, 1: string|null, 2: string, 3: string, 4: bool, 5?: bool}> */
	public static function stored_check_result_provider(): array {
		$at = '2026-11-21T10:00:00Z';

		return array(
			'passed earlier'           => array(
				array(
					'outcome'    => 'verified',
					'checked_at' => $at,
				),
				null,
				'is-ok',
				'Booster reached it at the last check.',
				true,
			),
			'branch not found, stored' => array(
				array(
					'outcome'    => 'branch_unavailable',
					'checked_at' => $at,
				),
				null,
				'is-warning',
				'Booster couldn&#039;t find it on the provider.',
				true,
			),
			'could not reach, stored'  => array(
				array(
					'outcome'    => 'unable_to_check',
					'checked_at' => $at,
				),
				null,
				'is-warning',
				'Booster couldn&#039;t reach it.',
				true,
			),
			'provider unavailable'     => array(
				array(
					'outcome'    => 'provider_unavailable',
					'checked_at' => $at,
				),
				null,
				'is-warning',
				'The Git provider is unavailable, so Booster couldn&#039;t check.',
				true,
				true,
			),
			'provider is back'         => array(
				array(
					'outcome'    => 'provider_unavailable',
					'checked_at' => $at,
				),
				null,
				'is-pending',
				'Booster hasn&#039;t checked it yet.',
				false,
			),
			'passed just now, stored'  => array(
				array(
					'outcome'    => 'verified',
					'checked_at' => $at,
				),
				'verified',
				'is-ok',
				'Booster can reach it.',
				true,
			),
			'check did not start'      => array(
				array(
					'outcome'    => 'verified',
					'checked_at' => $at,
				),
				'unable_to_check',
				'is-warning',
				'Booster couldn&#039;t reach it.',
				false,
			),
			'nothing on record'        => array( null, null, 'is-pending', 'Booster hasn&#039;t checked it yet.', false ),
		);
	}

	public function test_the_card_describes_the_stored_branch_after_a_refused_save(): void {
		$provider_code              = 'gh';
		$provider_webhook_available = true;
		$branch_value               = 'gone'; // The refused form value.
		$saved_branch_value         = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'This package tracks the branch <code>main</code>.', $html );
		self::assertStringNotContainsString( 'gone', $html );
	}

	/** @param array{outcome: string, checked_at: string}|null $evidence */
	#[DataProvider( 'stored_subdirectory_result_provider' )]
	public function test_the_subfolder_row_uses_a_stored_not_found_but_the_warning_belongs_to_the_checking_request( ?array $evidence, ?string $request_outcome, string $css_class, string $sentence, bool $shows_warning ): void {
		$provider_code                    = 'gh';
		$provider_webhook_available       = true;
		$branch_value                     = 'main';
		$saved_subdirectory_value         = 'packages/example';
		$deployment_policy                = DeploymentPolicy::MANUAL->value;
		$is_package_edit                  = true;
		$repository_branch_check_evidence = $evidence;
		$repository_branch_check_outcome  = $request_outcome;
		$package_branch_readiness         = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item ' . $css_class . '">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Repository subdirectory<\/strong>/s', $html );
		self::assertStringContainsString( $sentence, $html );
		self::assertSame( $shows_warning, str_contains( $html, 'data-ran-booster-repository-branch-check' ) );
	}

	/** @return array<string, array{array{outcome: string, checked_at: string}|null, string|null, string, string, bool}> */
	public static function stored_subdirectory_result_provider(): array {
		$at = '2026-11-21T10:00:00Z';

		return array(
			'not found, stored'        => array(
				array(
					'outcome'    => 'subdirectory_unavailable',
					'checked_at' => $at,
				),
				null,
				'is-warning',
				'The subdirectory <code>packages/example</code> was not found at this branch.',
				false,
			),
			'could not check, stored'  => array(
				array(
					'outcome'    => 'subdirectory_unverified',
					'checked_at' => $at,
				),
				null,
				'is-warning',
				'The subdirectory <code>packages/example</code> could not be checked.',
				false,
			),
			'not found, just now'      => array(
				array(
					'outcome'    => 'subdirectory_unavailable',
					'checked_at' => $at,
				),
				'subdirectory_unavailable',
				'is-warning',
				'The subdirectory <code>packages/example</code> was not found at this branch.',
				true,
			),
			'stored pass says nothing' => array(
				array(
					'outcome'    => 'verified',
					'checked_at' => $at,
				),
				null,
				'is-pending',
				'will be checked when Booster prepares the deployment archive.',
				false,
			),
		);
	}

	public function test_only_a_passing_check_gets_the_green_tick_for_a_saved_branch_package(): void {
		$provider_code              = 'gh';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$provider_repository_id     = 'repo-42';
		$repository_value           = 'owner/example';
		$package_branch_readiness   = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);
		$expected                   = array(
			''                     => 'is-pending',
			'unable_to_check'      => 'is-warning',
			'provider_unavailable' => 'is-warning',
			'branch_unavailable'   => 'is-warning',
			'branch_redirected'    => 'is-warning',
			'verified'             => 'is-ok',
		);
		foreach ( $expected as $outcome => $css_class ) {
			$repository_branch_check_outcome = '' === $outcome ? null : $outcome;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$html = (string) ob_get_clean();

			self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item ' . $css_class . '">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html, $outcome );
		}
	}

	/** @return array<string, array{string, string, string}> */
	public static function repository_branch_check_outcome_provider(): array {
		return array(
			'verified'               => array( 'verified', 'is-ok', 'This package tracks the branch <code>test</code>. Booster can reach it.' ),
			'branch not found'       => array( 'branch_unavailable', 'is-warning', 'This package tracks the branch <code>test</code>. Booster couldn&#039;t find it on the provider.' ),
			'redirected'             => array( 'branch_redirected', 'is-warning', 'This package tracks the branch <code>test</code>. Booster was redirected when it looked for it.' ),
			'unable to check'        => array( 'unable_to_check', 'is-warning', 'This package tracks the branch <code>test</code>. Booster couldn&#039;t reach it.' ),
			'provider unavailable'   => array( 'provider_unavailable', 'is-warning', 'This package tracks the branch <code>test</code>. The Git provider is unavailable, so Booster couldn&#039;t check.' ),
			'credential rejected'    => array( 'credential_rejected', 'is-warning', 'This package tracks the branch <code>test</code>. The Git provider rejected the selected credential. Replace or update it.' ),
			'credential expired'     => array( 'credential_expired', 'is-warning', 'This package tracks the branch <code>test</code>. The selected credential has expired. Replace or update it.' ),
			'credential unavailable' => array( 'credential_unavailable', 'is-warning', 'This package tracks the branch <code>test</code>. Booster could not read the saved credential.' ),
			'access denied'          => array( 'access_denied', 'is-warning', 'This package tracks the branch <code>test</code>. The Git provider denied access. Check the credential permissions and repository access.' ),
			'not found or no access' => array( 'not_found_or_no_access', 'is-warning', 'This package tracks the branch <code>test</code>. The repository was not found, or the selected credential cannot access it. Check that it exists and that the selected credential can access it.' ),
			'repository changed'     => array( 'repository_changed', 'is-warning', 'This package tracks the branch <code>test</code>. The repository changed identity. Review the package source.' ),
			'rate limited'           => array( 'rate_limited', 'is-warning', 'This package tracks the branch <code>test</code>. The Git provider rate limit was reached. Wait for its quota to reset or use an authenticated credential.' ),
			'provider unreachable'   => array( 'provider_unreachable', 'is-warning', 'This package tracks the branch <code>test</code>. The Git provider could not be reached or returned an invalid response. Try again later.' ),
			'subdirectory missing'   => array( 'subdirectory_unavailable', 'is-ok', 'This package tracks the branch <code>test</code>. Booster can reach it.' ),
			'subdirectory unknown'   => array( 'subdirectory_unverified', 'is-ok', 'This package tracks the branch <code>test</code>. Booster can reach it.' ),
			'subdirectory deferred'  => array( 'subdirectory_deferred', 'is-ok', 'This package tracks the branch <code>test</code>. Booster can reach it.' ),
		);
	}

	#[DataProvider( 'blocked_receiver_reason_provider' )]
	public function test_blocked_receiver_reasons_provide_bounded_diagnostics_guidance(
		string $reason_code
	): void {
		$provider_code              = 'bb';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'webhook_settings_url' => 'https://bitbucket.org/workspace/example/admin/webhooks',
			'site'                 => array(
				'status'       => 'blocked',
				'reason_codes' => array( $reason_code ),
				'callback_url' => 'https://site.example/wp-json/ran-booster/v1/webhooks/bb',
			),
			'repository'           => array(
				'repository'            => 'workspace/example',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Local webhook requirements need attention.', $html );
		self::assertStringContainsString( 'Webhook health', $html );
		self::assertStringContainsString( '<button type="button" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" disabled aria-disabled="true">Manage webhooks</button>', $html );
		self::assertStringNotContainsString( '<a href=', $html );
		self::assertStringNotContainsString( 'Review Booster diagnostics', $html );
		self::assertStringNotContainsString( 'GitHub', $html );
	}

	/**
	 * @param string|list<string> $reason_codes
	 * @param array<string, bool> $capabilities
	 */
	#[DataProvider( 'retained_receiver_reason_provider' )]
	public function test_retained_receiver_row_states_the_shared_reason_with_one_link_to_its_fix( string|array $reason_codes, string $pattern, array $capabilities = array(), bool $multisite = false ): void {
		$provider_code                                 = 'gh';
		$settings_url                                  = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available                    = true;
		$branch_value                                  = 'main';
		$deployment_policy                             = DeploymentPolicy::MANUAL->value;
		$is_package_edit                               = true;
		$package_branch_readiness                      = array(
			'retained'   => true,
			'site'       => array(
				'status'       => 'blocked',
				'reason_codes' => (array) $reason_codes,
			),
			'repository' => array(
				'repository_id'         => 'repo-42',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'none',
			),
		);
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = $multisite;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = $capabilities + array( 'manage_options' => true );
		$GLOBALS['ran_booster_webhook_display_test_blog_id']      = 7;

		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		} finally {
			$html = (string) ob_get_clean();
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_webhook_display_test_multisite'], $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_blog_id'] );
		}

		self::assertMatchesRegularExpression( $pattern, $html );
		self::assertStringNotContainsString( 'Manual deployments remain available', $html );
		self::assertStringNotContainsString( 'Review WordPress URLs', $html );
		self::assertStringNotContainsString( 'Review Booster diagnostics', $html );
		// The signing-secret link sits inside its sentence and leads to the repository's webhook setup, network-aware.
		$base = $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/';
		self::assertStringContainsString( 'No matching local <a href="' . $base . 'admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42">webhook secret</a> is saved.', $html );
		self::assertStringNotContainsString( 'Manage webhook secrets', $html );
	}

	/** @return array<string, array{0:string|list<string>,1:string,2?:array<string,bool>,3?:bool}> */
	public static function retained_receiver_reason_provider(): array {
		return array(
			'public HTTPS, linked'                => array( 'callback_requires_public_https', '~This site needs a <a href="https://example\.test/wp-admin/options-general\.php">public HTTPS URL</a> to receive webhooks; manual updates still work\.~' ),
			'public HTTPS, no manage_options'     => array( 'callback_requires_public_https', '~This site needs a public HTTPS URL to receive webhooks; manual updates still work\.\s*</span>~', array( 'manage_options' => false ) ),
			'public HTTPS, multisite'             => array( 'callback_requires_public_https', '~This site needs a <a href="https://example\.test/wp-admin/network/site-info\.php\?id=7">public HTTPS URL</a> to receive~', array( 'manage_sites' => true ), true ),
			'database, no manual claim'           => array( 'database_unavailable', '~Webhook setup is paused while Booster&#039;s <a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster&amp;tab=troubleshooting">database storage</a> needs attention\.\s*</span>~' ),
			'database, multisite'                 => array( 'database_unavailable', '~<a href="https://example\.test/wp-admin/network/admin\.php\?page=ran-booster&amp;tab=troubleshooting">database storage</a>~', array(), true ),
			'secure storage'                      => array( 'secrets_storage_unavailable', '~Webhook setup is paused while <a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster-settings#ran-booster-storage">secure credential storage</a> is unavailable; public repositories still update manually\.~' ),
			'package inventory, no manual claim'  => array( 'managed_packages_unavailable', '~Webhook setup is paused because Booster couldn&#039;t read its <a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster-plugins">managed packages</a>\.\s*</span>~' ),
			'address and database, database wins' => array( array( 'callback_requires_public_https', 'database_unavailable' ), '~<strong>Webhook receiver</strong>\\s*<span>\\s*Webhook setup is paused while Booster&#039;s <a href="[^"]*">database storage</a> needs attention\\.\\s*</span>~' ),
			'unconfirmed, unlinked'               => array( 'unrecognized_reason', '~<strong>Webhook receiver</strong>\s*<span>\s*Webhook setup is unavailable until Booster can confirm this managed repository\.\s*</span>~' ),
		);
	}

	/** @return array<string, array{string}> */
	public static function blocked_receiver_reason_provider(): array {
		return array(
			'database unavailable'         => array(
				'database_unavailable',
			),
			'secrets storage unavailable'  => array(
				'secrets_storage_unavailable',
			),
			'managed packages unavailable' => array(
				'managed_packages_unavailable',
			),
			'unknown reason'               => array(
				'unrecognized_reason',
			),
		);
	}

	public function test_automatic_mode_shows_awarning_when_local_readiness_is_incomplete(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::AUTOMATIC->value;
		$is_package_edit            = true;
		$package_branch_readiness   = null;

		$GLOBALS['ran_booster_package_view_translations']['ran-booster']['Needs attention'] = 'Attention & "review"';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		unset( $GLOBALS['ran_booster_package_view_translations'] );
		self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-high-intent" data-ran-booster-badge data-ran-booster-badge-intent="high">Attention &amp; &quot;review&quot;</span>', $html );
		self::assertSame( 1, substr_count( $html, '<span id="ran-booster-branch-readiness-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4">Branch readiness</span>' ) );
		self::assertStringContainsString( 'Local webhook requirements need attention.', $html );
	}

	#[DataProvider( 'branch_notice_states' )]
	public function test_branch_notice_preserves_server_state_and_action( ?string $outcome, string $message, string $package_type ): void {
		$provider_code                   = 'gh';
		$settings_url                    = 'https://example.test/wp-admin/admin.php?page=ran-booster-' . $package_type . 's&package=example';
		$provider_webhook_available      = true;
		$branch_value                    = 'main';
		$deployment_policy               = DeploymentPolicy::MANUAL->value;
		$is_package_edit                 = true;
		$package_branch_readiness        = null;
		$repository_branch_check_outcome = $outcome;
		$package_mutation_available      = false; // A paused or unavailable source still offers Check branch.
		$package_return_args             = array( 'return_type' => $package_type );
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings( $package_type );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		if ( in_array( $outcome, array( 'branch_unavailable', 'branch_redirected' ), true ) ) {
			self::assertStringNotContainsString( 'Booster can reach it.', $html );
			self::assertStringNotContainsString( 'Booster reached it at the last check.', $html );
		}

		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>' ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		$xpath  = new \DOMXPath( $document );
		$notice = $document->getElementById( 'ran-booster-repository-branch-check-error' );
		self::assertInstanceOf( \DOMElement::class, $notice );
		self::assertTrue( $notice->hasAttribute( 'data-ran-booster-ui-notice' ) );
		self::assertSame( '' !== $message ? 'warning' : 'error', $notice->getAttribute( 'data-ran-booster-ui-notice-intent' ) );
		self::assertSame( '' === $message, $notice->hasAttribute( 'hidden' ) );
		self::assertSame( '' !== $message, $notice->hasAttribute( 'data-ran-booster-repository-branch-check' ) );
		self::assertSame( '' !== $message ? 'alert' : '', $notice->getAttribute( 'role' ) );
		self::assertSame( '-1', $notice->getAttribute( 'tabindex' ) );
		$intent = '' !== $message ? 'warning' : 'error';
		self::assertSame( 'notice notice-' . $intent . ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $intent, $notice->getAttribute( 'class' ) );
		$primary = $xpath->query( './div[@class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description"][@data-ran-booster-ui-notice-content]/p[@data-ran-booster-ui-notice-primary]', $notice );
		$icon    = $xpath->query( './div[@data-ran-booster-ui-notice-content]/following-sibling::*[1][local-name()="svg"][@class="ran-wp-ui-notice__icon"][@aria-hidden="true"]', $notice );
		self::assertNotFalse( $icon );
		self::assertCount( 1, $icon );
		self::assertNotFalse( $primary );
		self::assertCount( 1, $primary );
		$paragraph = $primary->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $paragraph );
		self::assertSame( '<p data-ran-booster-ui-notice-primary>' . $message . '</p>', $document->saveHTML( $paragraph ) );
		// Check now is its own GET form back to this page: it posts nothing to the save form.
		$forms = $xpath->query( '//form[@method="get"][@data-ran-booster-submit-busy][button[@type="submit"][normalize-space()="Check now"]]' );
		self::assertNotFalse( $forms );
		self::assertCount( 1, $forms );
		$form = $forms->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $form );
		$button = $form->getElementsByTagName( 'button' )->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $button );
		self::assertSame( 'https://example.test/wp-admin/admin.php#ran-booster-branch-readiness', $form->getAttribute( 'action' ) );
		self::assertFalse( $button->hasAttribute( 'form' ) || $button->hasAttribute( 'name' ) || $button->hasAttribute( 'disabled' ) );
		self::assertStringContainsString( 'data-ran-booster-busy-label="Checking…"', $html );
		self::assertSame( 'Checking the branch. This can take a few seconds.', $button->getAttribute( 'data-ran-booster-busy-message' ) );
		$fields = array();
		$hidden = $xpath->query( './input[@type="hidden"]', $form );
		self::assertNotFalse( $hidden );
		foreach ( $hidden as $field ) {
			self::assertInstanceOf( \DOMElement::class, $field );
			$fields[ $field->getAttribute( 'name' ) ] = $field->getAttribute( 'value' );
		}
		self::assertSame(
			array(
				'page'                                 => 'ran-booster-' . $package_type . 's',
				'package'                              => $identifier_value,
				'source_view'                          => 'branch',
				'ran_booster_repository_branch_check'  => '0123456789abcdef',
				'_ran_booster_repository_branch_nonce' => 'check-nonce',
				'return_type'                          => $package_type,
			),
			$fields
		);
	}

	/** @return array{\RAN\Admin\PackagePagePresenter, string, array{ran_booster_repository_branch_check: string, _ran_booster_repository_branch_nonce: string}} */
	private static function check_branch_bindings( string $type = 'plugin' ): array {
		return array(
			'plugin' === $type ? \RAN\Admin\PackagePagePresenter::plugin() : \RAN\Admin\PackagePagePresenter::theme(),
			'plugin' === $type ? 'example/example.php' : 'example',
			array(
				'ran_booster_repository_branch_check'  => '0123456789abcdef',
				'_ran_booster_repository_branch_nonce' => 'check-nonce',
			),
		);
	}

	/** @return iterable<string, array{?string, string, string}> */
	public static function branch_notice_states(): iterable {
		$states = array(
			'branch_unavailable'       => 'The saved branch could not be found. Check the branch name on the provider.',
			'branch_redirected'        => 'The repository or branch lookup was redirected. If the branch was renamed, update the branch in package settings; if the repository was renamed or moved, confirm the current name on the provider, stop managing the package without deleting it, and connect it again under the new repository name.',
			'provider_unavailable'     => 'The saved Git provider is unavailable, so Booster could not check the repository and branch.',
			'unable_to_check'          => 'Booster could not access the saved repository and branch. Check the branch name and repository access, then try again.',
			'credential_rejected'      => 'The Git provider rejected the selected credential. Replace or update it.',
			'credential_expired'       => 'The selected credential has expired. Replace or update it.',
			'credential_unavailable'   => 'Booster could not read the saved credential. Check Secure credential storage in Settings, confirm the credential is still saved, then retry.',
			'access_denied'            => 'The Git provider denied access. Check the credential permissions and repository access.',
			'not_found_or_no_access'   => 'The repository was not found, or the selected credential cannot access it. Check that it exists and that the selected credential can access it.',
			'repository_changed'       => 'The repository changed identity. Review the package source.',
			'rate_limited'             => 'The Git provider rate limit was reached. Wait for its quota to reset or use an authenticated credential.',
			'provider_unreachable'     => 'The Git provider could not be reached or returned an invalid response. Try again later.',
			'subdirectory_unavailable' => 'The saved branch is accessible, but Booster could not find the configured subdirectory. Check the path and try again.',
			'subdirectory_unverified'  => 'The saved branch is accessible, but Booster could not check the configured subdirectory. Try again later.',
			'verified'                 => '',
			'subdirectory_deferred'    => '',
			'unknown'                  => '',
		);
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( $states as $outcome => $message ) {
				yield $type . ' ' . $outcome => array( $outcome, $message, $type );
			}
			yield $type . ' null' => array( null, '', $type );
		}
	}

	public function test_verified_repository_branch_check_uses_only_the_green_repository_row(): void {
		$provider_code                   = 'gh';
		$settings_url                    = 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme';
		$provider_webhook_available      = true;
		$branch_value                    = 'main';
		$deployment_policy               = DeploymentPolicy::MANUAL->value;
		$is_package_edit                 = true;
		$saved_subdirectory_value        = '';
		$package_branch_readiness        = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'none',
			),
		);
		$repository_branch_check_outcome = 'verified';
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings( 'theme' );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'notice notice-success inline', $html );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-repository-branch-check' ) );
		self::assertStringContainsString( 'This package tracks the branch <code>main</code>. Booster can reach it.', $html );
		self::assertStringContainsString( 'Repository root (no subdirectory).', $html );
		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-ok">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Repository subdirectory<\/strong>/s', $html );
		self::assertStringNotContainsString( 'is saved.', $html );
		self::assertStringNotContainsString( 'Local evidence refreshed.', $html );
		self::assertStringContainsString( '<input type="hidden" name="source_view" value="branch">', $html );
		self::assertStringNotContainsString( 'hx-push-url=', $html );
	}

	public function test_failed_repository_branch_check_shows_one_transient_warning_without_claiming_readiness(): void {
		$provider_code                   = 'gh';
		$settings_url                    = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available      = true;
		$branch_value                    = 'main';
		$deployment_policy               = DeploymentPolicy::AUTOMATIC->value;
		$is_package_edit                 = true;
		$package_branch_readiness        = null;
		$repository_branch_check_outcome = 'unable_to_check';
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning', $html );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-repository-branch-check' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-repository-branch-check-error"' ) );
		self::assertMatchesRegularExpression(
			'/id="ran-booster-repository-branch-check-error"\s+class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning"\s+role="alert"\s+tabindex="-1"\s+data-ran-booster-repository-branch-check\s+data-feedback-key="package_branch_check"\s+data-feedback-summary="Branch check needs attention\."\s+data-ran-booster-ui-notice\s+data-ran-booster-ui-notice-intent="warning"\s*>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p data-ran-booster-ui-notice-primary>Booster could not access the saved repository and branch\. Check the branch name and repository access, then try again\.<\/p>\s*<\/div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*aria-hidden="true"[^>]*>(?:<path [^>]*><\/path>)+<\/svg>\s*<\/div>/',
			$html
		);
		self::assertLessThan(
			strpos( $html, '>Check now</button>' ),
			strpos( $html, 'id="ran-booster-repository-branch-check-error"' )
		);
		self::assertStringContainsString( 'Booster could not access the saved repository and branch. Check the branch name and repository access, then try again.', $html );
		self::assertStringNotContainsString( 'Local evidence refreshed.', $html );
		self::assertStringNotContainsString( 'were verified', $html );
	}

	public function test_check_branch_button_carries_save_and_check_marker_for_plugins_and_themes(): void {
		$previous_capabilities = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			foreach ( array(
				array( 'plugin', 'update_plugins' ),
				array( 'theme', 'update_themes' ),
			) as [$type, $edit_capability] ) {
				$provider_code              = 'gh';
				$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's&package=example';
				$provider_webhook_available = true;
				$branch_value               = 'main';
				$deployment_policy          = DeploymentPolicy::MANUAL->value;
				$is_package_edit            = true;
				$package_branch_readiness   = null;
				[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings( $type );

				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options' => true,
					$edit_capability => true,
				);
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
				$editable_html = (string) ob_get_clean();

				self::assertMatchesRegularExpression(
					'/<button\b[^>]*\bid="ran-booster-branch-readiness-check"[^>]*\bdata-ran-booster-save-and-check\b[^>]*>Check now<\/button>/s',
					$editable_html,
					'Branch readiness Check now button must expose the Save and check enhancement hook when the user can edit ' . $type . 's.'
				);

				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options' => true,
					$edit_capability => false,
				);
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
				$readonly_html = (string) ob_get_clean();

				self::assertMatchesRegularExpression(
					'/<button\b[^>]*\bid="ran-booster-branch-readiness-check"[^>]*>Check now<\/button>/s',
					$readonly_html,
					'Standalone Check now button must remain available for ' . $type . 's without edit capability.'
				);
				self::assertStringNotContainsString(
					'data-ran-booster-save-and-check',
					$readonly_html,
					'Check now must not expose Save and check when the user lacks ' . $edit_capability . '.'
				);
			}
		} finally {
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			}
		}
	}

	/**
	 * @param array{outcome?: string, checked_at?: string, update_attempt?: array{outcome: string, at: string}} $evidence
	 */
	#[DataProvider( 'newest_evidence_provider' )]
	public function test_saved_repository_row_reports_the_newest_evidence_between_branch_check_and_update_attempt(
		array $evidence,
		?string $request_outcome,
		string $css_class,
		string $expected_sentence,
		string $expected_date_line,
		bool $names_credential
	): void {
		$provider_code                       = 'gh';
		$provider_webhook_available          = true;
		$branch_value                        = 'main';
		$deployment_policy                   = DeploymentPolicy::MANUAL->value;
		$is_package_edit                     = true;
		$repository_branch_check_evidence    = $evidence;
		$repository_branch_check_outcome     = $request_outcome;
		$saved_branch_check_credential_label = 'Deploy <PAT>';
		$saved_update_credential_label       = 'Deploy <PAT>';
		$package_branch_readiness            = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item ' . $css_class . '">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringContainsString( 'This package tracks the branch <code>main</code>. ' . $expected_sentence, $html );
		$expected_formatted = str_replace(
			array( '{2026-11-21T10:05:00Z}', '{2026-11-21T10:10:00Z}' ),
			array(
				\RAN\Admin\PackageStatusProjection::format_site_datetime( strtotime( '2026-11-21T10:05:00Z' ) ),
				\RAN\Admin\PackageStatusProjection::format_site_datetime( strtotime( '2026-11-21T10:10:00Z' ) ),
			),
			$expected_date_line
		);
		self::assertStringContainsString( $expected_formatted, $html );
		self::assertSame( $names_credential, str_contains( $html, 'Deploy &lt;PAT&gt;' ) );
		self::assertStringNotContainsString( 'Deploy <PAT>', $html );
		self::assertStringNotContainsString( 'Repository access', $html );
	}

	/** @return array<string, array{array{outcome?: string, checked_at?: string, update_attempt?: array{outcome: string, at: string}}, ?string, string, string, string, bool}> */
	public static function newest_evidence_provider(): array {
		return array(
			'newer failed update beats older passing check (credential rejected)' => array(
				array(
					'outcome'        => 'verified',
					'checked_at'     => '2026-11-21T10:00:00Z',
					'update_attempt' => array(
						'outcome' => 'credential_rejected',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				null,
				'is-warning',
				'The Git provider rejected the credential &quot;Deploy &lt;PAT&gt;&quot;. Replace or update it.',
				'Last update attempt: {2026-11-21T10:05:00Z}.',
				true,
			),
			'newer failed update beats older passing check (rate limited, no credential named)' => array(
				array(
					'outcome'        => 'verified',
					'checked_at'     => '2026-11-21T10:00:00Z',
					'update_attempt' => array(
						'outcome' => 'rate_limited',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				null,
				'is-warning',
				'The Git provider rate limit was reached. Wait for its quota to reset or use an authenticated credential.',
				'Last update attempt: {2026-11-21T10:05:00Z}.',
				false,
			),
			'newer failed update beats older passing check (provider unreachable, no credential named)' => array(
				array(
					'outcome'        => 'verified',
					'checked_at'     => '2026-11-21T10:00:00Z',
					'update_attempt' => array(
						'outcome' => 'provider_unreachable',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				null,
				'is-warning',
				'The Git provider could not be reached or returned an invalid response. Try again later.',
				'Last update attempt: {2026-11-21T10:05:00Z}.',
				false,
			),
			'newer passing check beats older failed update (no credential named)' => array(
				array(
					'outcome'        => 'verified',
					'checked_at'     => '2026-11-21T10:10:00Z',
					'update_attempt' => array(
						'outcome' => 'credential_rejected',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				null,
				'is-ok',
				'Booster reached it at the last check.',
				'Checked <time datetime="2026-11-21T10:10:00Z">{2026-11-21T10:10:00Z}</time>',
				false,
			),
			'newer passing update beats older failed check (no credential named)' => array(
				array(
					'outcome'        => 'access_denied',
					'checked_at'     => '2026-11-21T10:00:00Z',
					'update_attempt' => array(
						'outcome' => 'verified',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				null,
				'is-ok',
				'Booster reached it during the last update.',
				'Last update: {2026-11-21T10:05:00Z}.',
				false,
			),
			'failed update without prior branch check' => array(
				array(
					'update_attempt' => array(
						'outcome' => 'not_found_or_no_access',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				null,
				'is-warning',
				'The repository was not found, or the credential &quot;Deploy &lt;PAT&gt;&quot; cannot access it. Check that the repository exists and that this credential can access it.',
				'Last update attempt: {2026-11-21T10:05:00Z}.',
				true,
			),
			'live passing check beats older failed update (no credential named)' => array(
				array(
					'outcome'        => 'verified',
					'checked_at'     => '2026-11-21T10:10:00Z',
					'update_attempt' => array(
						'outcome' => 'credential_rejected',
						'at'      => '2026-11-21T10:05:00Z',
					),
				),
				'verified',
				'is-ok',
				'Booster can reach it.',
				'Checked <time datetime="2026-11-21T10:10:00Z">{2026-11-21T10:10:00Z}</time>',
				false,
			),
		);
	}

	#[DataProvider( 'credential_naming_provider' )]
	public function test_credential_is_named_only_when_it_is_the_cause( string $outcome, bool $expects_credential_name ): void {
		$provider_code                       = 'gh';
		$provider_webhook_available          = true;
		$branch_value                        = 'main';
		$deployment_policy                   = DeploymentPolicy::MANUAL->value;
		$is_package_edit                     = true;
		$repository_branch_check_outcome     = $outcome;
		$saved_branch_check_credential_label = 'Production PAT';
		$saved_update_credential_label       = 'Production PAT';
		$package_branch_readiness            = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertSame( $expects_credential_name, str_contains( $html, 'Production PAT' ), $outcome );
		self::assertStringNotContainsString( 'Repository access', $html );
	}

	/** @return array<string, array{string, bool}> */
	public static function credential_naming_provider(): array {
		return array(
			'verified'                 => array( 'verified', false ),
			'subdirectory_deferred'    => array( 'subdirectory_deferred', false ),
			'subdirectory_unavailable' => array( 'subdirectory_unavailable', false ),
			'subdirectory_unverified'  => array( 'subdirectory_unverified', false ),
			'branch_unavailable'       => array( 'branch_unavailable', false ),
			'branch_redirected'        => array( 'branch_redirected', false ),
			'repository_changed'       => array( 'repository_changed', false ),
			'rate_limited'             => array( 'rate_limited', false ),
			'provider_unreachable'     => array( 'provider_unreachable', false ),
			'provider_unavailable'     => array( 'provider_unavailable', false ),
			'unable_to_check'          => array( 'unable_to_check', false ),
			'credential_rejected'      => array( 'credential_rejected', true ),
			'credential_expired'       => array( 'credential_expired', true ),
			'credential_unavailable'   => array( 'credential_unavailable', true ),
			'access_denied'            => array( 'access_denied', true ),
			'not_found_or_no_access'   => array( 'not_found_or_no_access', true ),
		);
	}

	public function test_cached_check_replay_yields_to_a_newer_update_attempt(): void {
		$provider_code                    = 'gh';
		$provider_webhook_available       = true;
		$branch_value                     = 'main';
		$deployment_policy                = DeploymentPolicy::MANUAL->value;
		$is_package_edit                  = true;
		$repository_branch_check_outcome  = 'verified';
		$repository_branch_check_replayed = true;
		$repository_branch_check_evidence = array(
			'outcome'        => 'verified',
			'checked_at'     => '2026-11-21T10:00:00Z',
			'update_attempt' => array(
				'outcome' => 'credential_rejected',
				'at'      => '2026-11-21T10:05:00Z',
			),
		);
		$saved_update_credential_label    = 'Deploy PAT';
		$package_branch_readiness         = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		$formatted_update_at = \RAN\Admin\PackageStatusProjection::format_site_datetime( strtotime( '2026-11-21T10:05:00Z' ) );
		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-warning">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringContainsString( 'The Git provider rejected the credential &quot;Deploy PAT&quot;. Replace or update it.', $html );
		self::assertStringContainsString( 'Last update attempt: ' . $formatted_update_at . '.', $html );
		self::assertStringNotContainsString( 'Booster can reach it.', $html );
		self::assertStringNotContainsString( 'Booster reached it at the last check.', $html );

		// A replayed failed check also yields to a newer passing update and does not show a stale warning notice.
		$repository_branch_check_outcome  = 'credential_rejected';
		$repository_branch_check_evidence = array(
			'outcome'        => 'credential_rejected',
			'checked_at'     => '2026-11-21T10:00:00Z',
			'update_attempt' => array(
				'outcome' => 'verified',
				'at'      => '2026-11-21T10:05:00Z',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$recovered = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-ok">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $recovered );
		self::assertStringContainsString( 'Booster reached it during the last update.', $recovered );
		self::assertStringContainsString( 'Last update: ' . $formatted_update_at . '.', $recovered );
		self::assertStringNotContainsString( 'data-ran-booster-repository-branch-check', $recovered );
		self::assertStringNotContainsString( 'Deploy PAT', $recovered );
	}

	public function test_dst_ambiguous_update_timestamp_does_not_override_a_branch_check_inside_the_overlap(): void {
		$provider_code                    = 'gh';
		$provider_webhook_available       = true;
		$branch_value                     = 'main';
		$deployment_policy                = DeploymentPolicy::MANUAL->value;
		$is_package_edit                  = true;
		$repository_branch_check_evidence = array(
			'outcome'        => 'verified',
			'checked_at'     => '2026-10-25T00:45:00Z',
			'update_attempt' => array(
				'outcome'     => 'credential_rejected',
				'at'          => '2026-10-25 01:15:00',
				'earliest_at' => '2026-10-25T00:15:00Z',
			),
		);
		$package_branch_readiness         = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-ok">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringContainsString( 'Booster reached it at the last check.', $html );
		self::assertStringContainsString(
			'Checked <time datetime="2026-10-25T00:45:00Z">' . \RAN\Admin\PackageStatusProjection::format_site_datetime( strtotime( '2026-10-25T00:45:00Z' ) ) . '</time>',
			$html
		);

		// When the branch check predates the earliest possible UTC instant, the update still wins.
		$repository_branch_check_evidence['checked_at'] = '2026-10-25T00:00:00Z';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$older_check = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-warning">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $older_check );
		self::assertStringContainsString(
			'Last update attempt: ' . \RAN\Admin\PackageStatusProjection::format_site_datetime( '2026-10-25 01:15:00' ) . '.',
			$older_check
		);
	}

	public function test_anonymous_public_not_found_avoids_naming_a_selected_credential_and_invalid_checked_at_is_omitted(): void {
		$provider_code                      = 'gh';
		$provider_webhook_available         = true;
		$branch_value                       = 'main';
		$deployment_policy                  = DeploymentPolicy::MANUAL->value;
		$is_package_edit                    = true;
		$saved_branch_check_uses_credential = false;
		$repository_branch_check_evidence   = array(
			'outcome'    => 'not_found_or_no_access',
			'checked_at' => 'not-a-date',
		);
		$package_branch_readiness           = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'The repository was not found, or it is private and requires a credential. Check that the repository exists, or select a credential that can access it.', $html );
		self::assertStringNotContainsString( 'selected credential', $html );
		self::assertStringNotContainsString( 'Last checked:', $html );
		self::assertStringNotContainsString( 'not-a-date', $html );
	}

	public function test_superseded_cached_check_replay_shows_newer_stored_check_and_suppresses_stale_warning(): void {
		$provider_code                       = 'gh';
		$provider_webhook_available          = true;
		$branch_value                        = 'main';
		$deployment_policy                   = DeploymentPolicy::MANUAL->value;
		$is_package_edit                     = true;
		$repository_branch_check_outcome     = 'credential_rejected';
		$repository_branch_check_replayed    = true;
		$repository_branch_check_replayed_at = '2026-11-21T10:00:00Z';
		$saved_branch_check_credential_label = 'Deploy PAT';
		$repository_branch_check_evidence    = array(
			'outcome'        => 'verified',
			'checked_at'     => '2026-11-21T10:10:00Z',
			'update_attempt' => array(
				'outcome' => 'verified',
				'at'      => '2026-11-21T10:05:00Z',
			),
		);
		$package_branch_readiness            = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => 'repo-42',
				'reason_codes'  => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		$expected_checked = 'Checked <time datetime="2026-11-21T10:10:00Z">' . \RAN\Admin\PackageStatusProjection::format_site_datetime( strtotime( '2026-11-21T10:10:00Z' ) ) . '</time>';
		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-ok">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $html );
		self::assertStringContainsString( 'Booster reached it at the last check.', $html );
		self::assertStringContainsString( $expected_checked, $html );
		self::assertStringNotContainsString( 'rejected the credential', $html );
		self::assertStringNotContainsString( 'Deploy PAT', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-branch-check', $html );

		// A legacy string transient replay without a timestamp is also superseded when the stored check differs.
		$repository_branch_check_replayed_at = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$legacy = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-ok">\s*<svg class="ran-booster-status-icon [^"]*"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Saved repository<\/strong>/s', $legacy );
		self::assertStringContainsString( 'Booster reached it at the last check.', $legacy );
		self::assertStringContainsString( $expected_checked, $legacy );
		self::assertStringNotContainsString( 'rejected the credential', $legacy );
		self::assertStringNotContainsString( 'data-ran-booster-repository-branch-check', $legacy );
	}

	public function test_branch_readiness_disclosure_open_rules_density_and_badge_for_plugins_and_themes(): void {
		foreach ( array(
			'plugin' => 'example/example.php',
			'theme'  => 'example-theme',
		) as $type => $identifier ) {
			$package_view               = 'theme' === $type
				? \RAN\Admin\PackagePagePresenter::theme()
				: \RAN\Admin\PackagePagePresenter::plugin();
			$identifier_value           = $identifier;
			$provider_code              = 'gh';
			$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's&package=' . rawurlencode( $identifier );
			$provider_webhook_available = true;
			$branch_value               = 'main';
			$is_package_edit            = true;
			$ready_branch_readiness     = array(
				'site'                    => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
				'repository'              => array(
					'repository_id'         => 'repo-42',
					'status'                => 'ready',
					'reason_codes'          => array(),
					'local_secret_coverage' => 'repository',
				),
				'verified_push_available' => true,
				'verified_push_at'        => null,
			);
			$verified_evidence          = array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-21T10:10:00Z',
			);

			// 1. Needs attention trigger (Automatic with missing secret / blocked site) -> starts open with Needs attention badge.
			$deployment_policy                = DeploymentPolicy::AUTOMATIC->value;
			$stored_deployment_policy         = $deployment_policy;
			$saved_subdirectory_value         = '';
			$repository_branch_check_outcome  = null;
			$repository_branch_check_evidence = $verified_evidence;
			$package_branch_readiness         = $ready_branch_readiness;
			$package_branch_readiness['repository']['local_secret_coverage'] = 'none';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$needs_attention_html = (string) ob_get_clean();

			self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-branch-readiness" data-ran-booster-ui-disclosure-density="compact"', $needs_attention_html );
			self::assertStringContainsString( 'data-ran-booster-readiness-session-key="branch:' . $type . ':' . $identifier . '"', $needs_attention_html );
			self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-readiness-disclosure"[^>]* open>/', $needs_attention_html );
			self::assertStringContainsString( 'data-ran-booster-badge-intent="high">Needs attention</span>', $needs_attention_html );
			self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Ready</span>', $needs_attention_html );

			// 2. Failing Saved repository trigger -> starts open without Ready badge.
			$deployment_policy                = DeploymentPolicy::MANUAL->value;
			$stored_deployment_policy         = $deployment_policy;
			$saved_subdirectory_value         = '';
			$repository_branch_check_outcome  = null;
			$repository_branch_check_evidence = array(
				'outcome'    => 'branch_unavailable',
				'checked_at' => '2026-11-21T10:10:00Z',
			);
			$package_branch_readiness         = $ready_branch_readiness;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$failed_repo_html = (string) ob_get_clean();

			self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-readiness-disclosure"[^>]* open>/', $failed_repo_html );
			self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Ready</span>', $failed_repo_html );
			self::assertStringNotContainsString( '>Needs attention</span>', $failed_repo_html );

			// 3. Failing Repository subdirectory trigger -> starts open without Ready badge.
			$deployment_policy                = DeploymentPolicy::MANUAL->value;
			$stored_deployment_policy         = $deployment_policy;
			$saved_subdirectory_value         = 'packages/example';
			$repository_branch_check_outcome  = 'subdirectory_unavailable';
			$repository_branch_check_evidence = $verified_evidence;
			$package_branch_readiness         = $ready_branch_readiness;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$failed_subdir_html = (string) ob_get_clean();

			self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-readiness-disclosure"[^>]* open>/', $failed_subdir_html );
			self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Ready</span>', $failed_subdir_html );

			// 4. All-ready cases (including Disabled and Manual with no push received yet and Automatic awaiting first push) -> start closed without Ready badge.
			foreach ( array( DeploymentPolicy::DISABLED->value, DeploymentPolicy::MANUAL->value, DeploymentPolicy::AUTOMATIC->value ) as $policy ) {
				$deployment_policy                = $policy;
				$stored_deployment_policy         = $policy;
				$saved_subdirectory_value         = '';
				$repository_branch_check_outcome  = null;
				$repository_branch_check_evidence = $verified_evidence;
				$package_branch_readiness         = $ready_branch_readiness;
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
				$closed_html = (string) ob_get_clean();

				self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-branch-readiness-disclosure"[^>]* open>/', $closed_html, $type . ' ' . $policy );
				self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Ready</span>', $closed_html, $type . ' ' . $policy );
				self::assertStringNotContainsString( '>Needs attention</span>', $closed_html, $type . ' ' . $policy );
			}
		}
	}

	public function test_branch_readiness_keeps_mains_three_rows_across_all_policies_and_retained_rows_only_when_retained(): void {
		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$is_package_edit            = true;

		// Disabled, Manual, and Automatic Branch packages all show the same three titled rows and NO extra webhook rows.
		foreach ( array( DeploymentPolicy::DISABLED->value, DeploymentPolicy::MANUAL->value, DeploymentPolicy::AUTOMATIC->value ) as $policy ) {
			$deployment_policy        = $policy;
			$stored_deployment_policy = $policy;
			$package_branch_readiness = array(
				'site'       => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
				'repository' => array(
					'repository_id'         => 'repo-42',
					'status'                => 'ready',
					'reason_codes'          => array(),
					'local_secret_coverage' => 'repository',
				),
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$html = (string) ob_get_clean();

			self::assertStringContainsString( '<strong>Saved repository</strong>', $html, $policy );
			self::assertStringContainsString( '<strong>Repository subdirectory</strong>', $html, $policy );
			self::assertStringContainsString( '<strong>Webhook health</strong>', $html, $policy );
			self::assertStringNotContainsString( '<strong>Webhook receiver</strong>', $html, $policy );
			self::assertStringNotContainsString( '<strong>Webhook secret</strong>', $html, $policy );
			self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Ready</span>', $html, $policy );
		}

		// Retained webhook cleanup on a Releases package keeps Webhook secret and Webhook receiver inside the switch panel, with main's Webhook health icon state.
		$release_managed          = true;
		$package_current_source   = 'release_asset';
		$package_source_view      = 'branch';
		$deployment_policy        = DeploymentPolicy::MANUAL->value;
		$stored_deployment_policy = $deployment_policy;
		$package_branch_readiness = array(
			'retained'   => true,
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id'         => 'repo-42',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$retained = (string) ob_get_clean();

		self::assertStringContainsString( '<strong>Webhook secret</strong>', $retained );
		self::assertStringContainsString( '<strong>Webhook receiver</strong>', $retained );
		self::assertMatchesRegularExpression( '/<li class="ran-booster-readiness-item is-neutral">\s*<svg class="ran-booster-status-icon is-not-applicable"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Webhook health<\/strong>/s', $retained );
	}

	public function test_repository_changed_with_different_confirm_suppresses_duplicate_generic_error_notice(): void {
		$provider_code                   = 'gh';
		$provider_webhook_available      = true;
		$branch_value                    = 'main';
		$deployment_policy               = DeploymentPolicy::MANUAL->value;
		$provider_repository_id          = '1315521150';
		$repository_value                = 'owner/booster-fixture-plugin';
		$is_package_edit                 = true;
		$repository_branch_check_outcome = 'repository_changed';
		$repository_confirm_result       = array(
			'outcome'       => 'different',
			'repository'    => 'owner/booster-fixture-plugin',
			'repository_id' => '999',
		);
		$package_branch_readiness        = array(
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id' => '1315521150',
				'reason_codes'  => array(),
			),
		);
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-repository-confirm-result"', $html );
		self::assertStringContainsString( '(ID <code>999</code>) than the one this package records (ID <code>1315521150</code>)', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-branch-check', $html, 'Generic repository_changed notice is suppressed when the richer different notice renders.' );
		self::assertStringNotContainsString( 'id="ran-booster-repository-changed-notice"', $html );
	}

	public function test_branch_reinstall_is_disabled_with_describedby_on_different_confirm_or_persisted_repository_changed_only(): void {
		$render_source_settings = static function (
			?string $check_outcome,
			?array $check_evidence,
			?array $confirm_result,
			array $reason_codes = array()
		): string {
			$package_mutation_available       = true;
			$package_source_choices           = array(
				'branch' => array(
					'heading'           => 'Branch',
					'description'       => 'Deploy a saved repository branch.',
					'url'               => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
					'disabled'          => false,
					'hydrated'          => true,
					'client_hydratable' => false,
				),
			);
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
			$repository_branch_check_outcome  = $check_outcome;
			$repository_branch_check_evidence = $check_evidence;
			$repository_confirm_result        = $confirm_result;
			$package_branch_readiness         = array(
				'site'       => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
				'repository' => array(
					'repository_id' => array() === $reason_codes ? '1315521150' : null,
					'reason_codes'  => $reason_codes,
				),
			);
			[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/source-settings.php';
			return (string) ob_get_clean();
		};

		// 1. Live different confirm -> Reinstall visible, disabled, aria-describedby points to #ran-booster-repository-confirm-result.
		$live_different = $render_source_settings(
			'repository_changed',
			array(
				'outcome'    => 'repository_changed',
				'checked_at' => '2026-11-21T10:00:00Z',
			),
			array(
				'outcome'       => 'different',
				'repository'    => 'owner/example',
				'repository_id' => '999',
			)
		);
		self::assertStringContainsString( 'id="ran-booster-repository-confirm-result"', $live_different );
		self::assertStringContainsString( 'data-ran-booster-repository-changed="1"', $live_different );
		self::assertStringContainsString( 'aria-describedby="ran-booster-repository-confirm-result"', $live_different );
		self::assertMatchesRegularExpression( '/<button\b[^>]*\bdisabled\b[^>]*\bdata-ran-booster-settings-reinstall\b/s', $live_different );

		// 2. Persisted repository_changed across reload -> Saved repository row explains it and Reinstall points aria-describedby at that row ID.
		$persisted_changed = $render_source_settings(
			null,
			array(
				'outcome'    => 'repository_changed',
				'checked_at' => '2026-11-21T10:00:00Z',
			),
			null
		);
		self::assertStringContainsString( 'id="ran-booster-branch-saved-repository-status"', $persisted_changed );
		self::assertStringContainsString( 'The repository changed identity. Review the package source.', $persisted_changed );
		self::assertStringContainsString( 'data-ran-booster-repository-changed="1"', $persisted_changed );
		self::assertStringContainsString( 'aria-describedby="ran-booster-branch-saved-repository-status"', $persisted_changed );
		self::assertStringContainsString( 'title="The repository changed identity."', $persisted_changed );
		self::assertStringNotContainsString( 'id="ran-booster-repository-changed-notice"', $persisted_changed );
		self::assertStringNotContainsString( 'reconnect', $persisted_changed );

		// 3. Conflict alone, renamed, current, and unavailable lookup do NOT disable Reinstall.
		foreach ( array(
			'conflict alone' => array( null, null, null, array( 'repository_identity_conflict' ) ),
			'renamed'        => array(
				'verified',
				null,
				array(
					'outcome'    => 'renamed',
					'repository' => 'owner/renamed',
				),
				array( 'repository_identity_conflict' ),
			),
			'current'        => array( 'verified', null, array( 'outcome' => 'current' ), array( 'repository_identity_conflict' ) ),
			'unavailable'    => array( 'verified', null, array( 'outcome' => 'unavailable' ), array( 'repository_identity_conflict' ) ),
		) as $label => $args ) {
			$allowed = $render_source_settings( $args[0], $args[1], $args[2], $args[3] );
			self::assertStringNotContainsString( 'data-ran-booster-repository-changed="1"', $allowed, $label );
			self::assertStringContainsString( 'data-update-can-run="1"', $allowed, $label );
		}
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function readopt_package_types(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php', 'ran-booster-plugins' );
		yield 'theme'  => array( 'theme', 'example', 'ran-booster-themes' );
	}

	#[DataProvider( 'readopt_package_types' )]
	public function test_different_repository_warning_shows_readopt_shortcut_only_with_all_three_capabilities(
		string $type,
		string $identifier,
		string $page_slug
	): void {
		$previous_capabilities = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$update_cap            = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$install_cap           = 'plugin' === $type ? 'install_plugins' : 'install_themes';
		$render                = static function ( array $confirm_result ) use ( $type ): string {
			$repository_confirm_result  = $confirm_result;
			$stored_deployment_policy   = DeploymentPolicy::MANUAL->value;
			$provider_code              = 'gh';
			$provider_webhook_available = true;
			$branch_value               = 'main';
			$deployment_policy          = DeploymentPolicy::MANUAL->value;
			$provider_repository_id     = '1315521150';
			$repository_value           = 'owner/booster-fixture';
			$is_package_edit            = true;
			$package_branch_readiness   = array(
				'site'       => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
				'repository' => array(
					'repository'            => 'owner/booster-fixture',
					'reason_codes'          => array( 'repository_identity_conflict' ),
					'local_secret_coverage' => 'unknown',
				),
			);
			[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings( $type );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			return (string) ob_get_clean();
		};

		try {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options' => true,
				$update_cap      => true,
				$install_cap     => true,
			);

			$different_html = $render(
				array(
					'outcome'       => 'different',
					'repository'    => 'owner/booster-fixture',
					'repository_id' => '999',
				)
			);
			$expected_href  = 'https://example.test/wp-admin/admin.php?page=' . $page_slug . '&amp;package=' . rawurlencode( $identifier ) . '&amp;readopt=1#ran-booster-danger-zone';
			self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>', $different_html );
			self::assertStringContainsString( 'class="ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline is-compact ran-wp-ui-notice__action-button"', $different_html );
			self::assertStringContainsString( 'href="' . $expected_href . '"', $different_html );
			self::assertStringContainsString( 'data-ran-booster-readopt-shortcut>Stop managing and connect again</a>', $different_html );
			self::assertSame( 1, substr_count( $different_html, 'data-ran-booster-readopt-shortcut' ) );

			// Omitted for every non-different outcome even with full capabilities.
			foreach ( array(
				'current'     => array( 'outcome' => 'current' ),
				'renamed'     => array(
					'outcome'    => 'renamed',
					'repository' => 'owner/renamed',
				),
				'unavailable' => array( 'outcome' => 'unavailable' ),
			) as $label => $result ) {
				$other_html = $render( $result );
				self::assertStringNotContainsString( 'Stop managing and connect again', $other_html, $label );
				self::assertStringNotContainsString( 'data-ran-booster-ui-notice-actions', $other_html, $label );
			}

			// Omitted when any one of the three capabilities is missing; warning sentence remains.
			foreach ( array( 'manage_options', $update_cap, $install_cap ) as $missing_cap ) {
				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options' => 'manage_options' !== $missing_cap,
					$update_cap      => $update_cap !== $missing_cap,
					$install_cap     => $install_cap !== $missing_cap,
				);
				$restricted_html                          = $render(
					array(
						'outcome'       => 'different',
						'repository'    => 'owner/booster-fixture',
						'repository_id' => '999',
					)
				);
				self::assertStringContainsString( 'To use it, stop managing this package and connect it again.', $restricted_html, $missing_cap );
				self::assertStringNotContainsString( 'Stop managing and connect again', $restricted_html, $missing_cap );
				self::assertStringNotContainsString( 'data-ran-booster-ui-notice-actions', $restricted_html, $missing_cap );
			}
		} finally {
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_danger_zone_opens_and_enables_readopt_hidden_input_when_readopt_is_requested(): void {
		$package = \RAN\Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$package->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/example', 'R_1', 'main' ) );
		$package->set_adoption_token( 'gh:R_1:11111111-1111-4111-8111-111111111111' );
		$package_view        = \RAN\Admin\PackagePagePresenter::plugin();
		$identifier_value    = 'example/example.php';
		$package_danger_open = false;

		$package_readopt = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
		$default_html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-danger-zone"', $default_html );
		self::assertStringNotContainsString( 'open data-ran-booster-force-open', $default_html );
		self::assertStringContainsString( '<input type="hidden" name="ran_booster[readopt]" value="0" data-ran-booster-readopt-input disabled>', $default_html );
		self::assertStringNotContainsString( 'name="ran_booster[readopt]" value="1"', $default_html );

		$package_danger_open = false;
		$package_readopt     = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
		$readopt_html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-danger-zone"', $readopt_html );
		self::assertMatchesRegularExpression( '/<details id="ran-booster-package-danger-zone"[^>]* open data-ran-booster-force-open/', $readopt_html );
		self::assertSame( 1, substr_count( $readopt_html, '<input type="hidden" name="ran_booster[readopt]" value="1" data-ran-booster-readopt-input>' ) );
	}

	public function test_create_view_prefills_connect_provider_repository_and_subdirectory_and_opens_advanced_settings(): void {
		$package_view              = \RAN\Admin\PackagePagePresenter::plugin();
		$explicit_provider         = true;
		$open_repository_picker    = false;
		$connect_identifier        = 'example/example.php';
		$connect_repository        = 'workspace/example-monorepo';
		$connect_provider          = 'bb';
		$connect_subdirectory      = 'packages/example';
		$connect_choices           = array(
			'choices' => array(
				array(
					'identifier'         => 'example/example.php',
					'name'               => 'Example',
					'eligible'           => true,
					'reason'             => '',
					'provider'           => '',
					'repository'         => '',
					'suggest_provider'   => '',
					'suggest_repository' => '',
					'working_copy'       => '',
				),
				array(
					'identifier'         => 'hello.php',
					'name'               => 'Hello',
					'eligible'           => false,
					'reason'             => 'single_file',
					'provider'           => '',
					'repository'         => '',
					'suggest_provider'   => '',
					'suggest_repository' => '',
					'working_copy'       => '',
				),
			),
			'managed' => array(),
		);
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
				array(
					'code'                       => 'bb',
					'label'                      => 'Bitbucket',
					'owner_label'                => 'Workspace',
					'repository_url_base'        => 'https://bitbucket.org/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();

		// The Connect select preselects the package; replacing its files needs explicit consent (#1424).
		self::assertMatchesRegularExpression( '/<option value="example\/example\.php"[^>]* selected="selected">Example<\/option>/', $html );
		self::assertStringContainsString( '<option value="" disabled>Hello (single file)</option>', $html );
		self::assertStringContainsString( 'name="ran_booster[confirm_replace]"', $html );
		self::assertStringContainsString( '>Replace files and connect</button>', $html );
		self::assertStringNotContainsString( 'name="ran_booster[exact_identifier]"', $html );
		self::assertMatchesRegularExpression( '/<option value="bb"[^>]* selected="selected"/', $html );
		self::assertStringContainsString( 'value="workspace/example-monorepo"', $html );
		self::assertStringContainsString( 'id="ran-booster-repository-subdirectory"', $html );
		self::assertStringContainsString( 'value="packages/example"', $html );
		self::assertStringContainsString( 'open data-ran-booster-force-open', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_branch_readiness_and_edit_surface_direct_filesystem_warning_for_non_direct_fs_method(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress FS_METHOD constant.
		define( 'FS_METHOD', 'ssh2' );

		$provider_code              = 'gh';
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
		$provider_webhook_available = true;
		$branch_value               = 'main';
		$deployment_policy          = DeploymentPolicy::MANUAL->value;
		$is_package_edit            = true;
		$package_branch_readiness   = array(
			'retained'   => false,
			'site'       => array(
				'status'       => 'ready',
				'reason_codes' => array(),
			),
			'repository' => array(
				'repository_id'         => 'repo-42',
				'repository'            => 'owner/example',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
		);
		[ $package_view, $identifier_value, $repository_branch_check_args ] = self::check_branch_bindings();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-readiness-disclosure"[^>]* open>/', $html );
		self::assertStringContainsString( 'class="ran-booster-readiness-list ran-booster-readiness-warnings" aria-label="Branch readiness warnings"', $html );
		self::assertStringContainsString( 'data-ran-booster-readiness-warning="direct_filesystem_unavailable"', $html );
		self::assertStringContainsString( 'Direct filesystem writes unavailable', $html );
		self::assertStringContainsString( 'FS_METHOD is set to ssh2 in wp-config.php, so direct filesystem writes are unavailable for unattended package updates.', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=diagnostics">Open Diagnostics</a>', $html );

		// Switch-to-branch webhook-rows-only subset omits the direct filesystem warning.
		$branch_readiness_webhook_rows_only = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		$rows_only_html = (string) ob_get_clean();
		unset( $branch_readiness_webhook_rows_only );
		self::assertStringNotContainsString( 'direct_filesystem_unavailable', $rows_only_html );
		self::assertStringNotContainsString( 'ran-booster-readiness-warnings', $rows_only_html );

		// Without manage_options, the warning stays visible while the Diagnostics link is omitted.
		unset( $direct_filesystem_warning );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$no_cap_html = (string) ob_get_clean();
			self::assertStringContainsString( 'FS_METHOD is set to ssh2 in wp-config.php', $no_cap_html );
			self::assertStringNotContainsString( 'Open Diagnostics', $no_cap_html );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $direct_filesystem_warning );
		}

		// Full Branch package Edit view renders the inline warning inside Branch readiness.
		$package = \RAN\Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$package->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main' ) );
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
		$package_source            = array(
			'current'     => 'branch',
			'selected'    => 'branch',
			'unavailable' => false,
		);
		$package_working_copy      = false;
		$package_confirm_action    = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-readiness-warning="direct_filesystem_unavailable"', $edit_html );
		self::assertStringContainsString( 'FS_METHOD is set to ssh2 in wp-config.php, so direct filesystem writes are unavailable for unattended package updates.', $edit_html );
		self::assertSame( 1, substr_count( $edit_html, 'data-ran-booster-readiness-warning="direct_filesystem_unavailable"' ) );
	}
}
