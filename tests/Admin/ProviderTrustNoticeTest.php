<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

require_once __DIR__ . '/AdminViewWordPressFunctions.php';

final class ProviderTrustNoticeTest extends TestCase {
	public function test_provider_trust_notice_omits_bundled_github_and_names_non_bundled_suppliers(): void {
		$secrets   = $this->createMock( SecretsFile::class );
		$both      = static fn (): ProviderRegistry => new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) );
		$presenter = static fn ( ProviderRegistry $registry ): ProviderSettingsPresenter => new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new CredentialUsageReader(),
			github_supplier: new GitHubSupplierNotice( $registry )
		);

		$bundled_registry  = GitHubSupplierState::apply( $both(), ProviderRegistry::GITHUB_BUNDLED );
		$bundled_presenter = $presenter( $bundled_registry );
		self::assertNull( $bundled_presenter->provider_trust_notice( 'gh' ) );
		self::assertSame(
			'A separate plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.',
			$bundled_presenter->provider_trust_notice( 'bb' )
		);

		$bundled_build = $bundled_presenter->build( 'gh' );
		self::assertIsArray( $bundled_build['provider'] );
		self::assertNull( $bundled_build['provider']['trust_notice'] );

		$bundled_projection = $bundled_presenter->build_profile_list_projection(
			$bundled_build + array(
				'provider_list_state' => array(
					'orderby'  => 'name',
					'order'    => 'asc',
					'per_page' => 20,
					'paged'    => 1,
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'search'   => '',
				),
			)
		);
		self::assertArrayNotHasKey( 'providerTrustDescription', $bundled_projection );

		$package_providers = array_column( $bundled_presenter->build_package_form()['providers'], null, 'code' );
		self::assertNull( $package_providers['gh']['trust_notice'] ?? null );
		self::assertSame(
			'A separate plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.',
			$package_providers['bb']['trust_notice'] ?? null
		);

		$replacement_registry  = GitHubSupplierState::apply( $both(), 'supplier-fixture-a', array( 'supplier-fixture-a' ) );
		$replacement_presenter = $presenter( $replacement_registry );
		$expected_replacement  = 'The supplier-fixture-a plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';
		self::assertSame( $expected_replacement, $replacement_presenter->provider_trust_notice( 'gh' ) );
		self::assertSame(
			'The supplier-fixture-a plugin provides GitHub and can read its saved credentials. Only use Git provider plugins you trust.',
			$replacement_presenter->provider_trust_notice( 'gh', 'GitHub' )
		);
		$replacement_build = $replacement_presenter->build( 'gh' );
		self::assertIsArray( $replacement_build['provider'] );
		self::assertSame( $expected_replacement, $replacement_build['provider']['trust_notice'] );
		$replacement_package_providers = array_column( $replacement_presenter->build_package_form()['providers'], null, 'code' );
		self::assertSame( $expected_replacement, $replacement_package_providers['gh']['trust_notice'] ?? null );

		foreach ( array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ) as $unavailable_state ) {
			$unavailable_registry  = GitHubSupplierState::apply(
				new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ),
				$unavailable_state,
				array( 'supplier-fixture-a', 'supplier-fixture-b' )
			);
			$unavailable_presenter = $presenter( $unavailable_registry );
			self::assertNull( $unavailable_presenter->provider_trust_notice( 'gh' ) );
			$unavailable_build = $unavailable_presenter->build( 'gh' );
			self::assertIsArray( $unavailable_build['provider'] );
			self::assertNull( $unavailable_build['provider']['trust_notice'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_active_declared_extension_names_the_extension_plugin_in_its_trust_notice(): void {
		require_once dirname( __DIR__ ) . '/Troubleshooting/OfficialBitbucketProviderFixture.php';
		$root = sys_get_temp_dir() . '/ran-trust-notice-provider-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated plugin fixture.
		mkdir( $root . '/ran-booster-bitbucket', 0700, true );
		$file = $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated catalogue file fixture.
		file_put_contents( $file, '<?php' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate the WordPress-owned path in a separate process.
		define( 'WP_PLUGIN_DIR', $root );
		try {
			$secrets                                    = $this->createMock( SecretsFile::class );
			$registry                                   = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) );
			$presenter                                  = new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() );
			$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );

			self::assertSame(
				'The Bitbucket Cloud plugin provides Official Bitbucket and can read its saved credentials. Only use Git provider plugins you trust.',
				$presenter->provider_trust_notice( 'bb' )
			);
			self::assertSame(
				'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.',
				$presenter->provider_trust_notice( 'bb', 'Bitbucket Cloud' )
			);
		} finally {
			unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated plugin fixture cleanup.
			unlink( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated plugin fixture cleanup.
			rmdir( dirname( $file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated plugin fixture cleanup.
			rmdir( $root );
		}
	}

	public function test_provider_page_renders_trust_notice_only_for_non_bundled_providers(): void {
		$bitbucket_notice = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';

		$bundled_html = $this->render_provider_page( null, 'overview' );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $bundled_html );
		self::assertStringNotContainsString( 'Only use Git provider plugins you trust', $bundled_html );

		foreach ( array( 'overview', 'credentials', 'signing-secrets' ) as $view ) {
			$addon_html = $this->render_provider_page( $bitbucket_notice, $view );
			self::assertSame(
				1,
				substr_count(
					$addon_html,
					'<div class="notice notice-info inline ran-booster-provider__trust-notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-provider-trust-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>' . $bitbucket_notice . '</p></div>'
				),
				$view
			);
			self::assertSame(
				1,
				substr_count( $addon_html, '<p class="description" data-ran-booster-provider-trust-notice>' . $bitbucket_notice . '</p>' ),
				$view . ' modal'
			);
		}

		$detail_html = $this->render_provider_page( $bitbucket_notice, 'overview', 'repositories', 'repo-1' );
		self::assertStringNotContainsString( 'ran-booster-provider__trust-notice', $detail_html );
	}

	public function test_credential_modal_renders_trust_notice_only_for_non_bundled_providers(): void {
		$bitbucket_notice = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';

		$bundled_html = $this->render_modals( 'gh', 'GitHub', null );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $bundled_html );
		self::assertStringNotContainsString( 'does not authenticate a third-party publisher', $bundled_html );
		self::assertStringNotContainsString( 'Git provider code', $bundled_html );

		$addon_html = $this->render_modals( 'bb', 'Bitbucket Cloud', $bitbucket_notice );
		self::assertSame( 1, substr_count( $addon_html, $bitbucket_notice ) );
		self::assertStringContainsString( '<p class="description" data-ran-booster-provider-trust-notice>' . $bitbucket_notice . '</p>', $addon_html );
		self::assertStringNotContainsString( 'does not authenticate a third-party publisher', $addon_html );
		self::assertStringNotContainsString( 'Git provider code', $addon_html );
	}

	public function test_portability_controller_propagates_trust_notice_only_for_non_bundled_providers(): void {
		$secrets  = $this->createMock( SecretsFile::class );
		$registry = GitHubSupplierState::apply(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) ),
			ProviderRegistry::GITHUB_BUNDLED
		);
		$settings = new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader(), github_supplier: new GitHubSupplierNotice( $registry ) );

		$reflection = new \ReflectionClass( PortabilityController::class );
		$controller = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'provider_settings' )->setValue( $controller, $settings );
		$reflection->getProperty( 'links' )->setValue( $controller, null );

		$gh_package    = new BlueprintPackage( 'plugin', 'gh/example.php', 'GH Example', 'gh', 'gh-repo-id', 'owner/gh', 'main', null );
		$bb_package    = new BlueprintPackage( 'plugin', 'bb/example.php', 'BB Example', 'bb', 'bb-repo-id', 'owner/bb', 'main', null );
		$gh_credential = new BlueprintCredential(
			'gh',
			'GitHub Token',
			'api-key',
			array(),
			'secret-gh',
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'gh/example.php',
				),
			)
		);
		$bb_credential = new BlueprintCredential(
			'bb',
			'Bitbucket Token',
			'api-key',
			array(),
			'secret-bb',
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'bb/example.php',
				),
			)
		);
		$expected_bb   = 'A separate plugin provides Fixture provider and can read its saved credentials. Only use Git provider plugins you trust.';

		$collect = new \ReflectionMethod( PortabilityController::class, 'provider_trust_notices' );
		self::assertSame( array(), $collect->invoke( $controller, new PackageBlueprint( array( $gh_package ), array( $gh_credential ) ) ) );
		self::assertSame( array( $expected_bb ), $collect->invoke( $controller, new PackageBlueprint( array( $gh_package, $bb_package ), array( $gh_credential ) ) ) );
		self::assertSame( array( $expected_bb ), $collect->invoke( $controller, new PackageBlueprint( array( $bb_package ), array() ) ) );
		self::assertSame( array( $expected_bb ), $collect->invoke( $controller, new PackageBlueprint( array( $gh_package, $bb_package ), array( $gh_credential, $bb_credential ) ) ) );

		$render = new \ReflectionMethod( PortabilityController::class, 'render_review' );
		$html   = $render->invoke(
			$controller,
			array(
				array(
					'name'       => 'BB Example',
					'identifier' => 'bb/example.php',
					'type'       => 'Plugin',
					'action'     => 'blocked',
					'reason'     => 'Credential required',
					'provider'   => 'bb',
				),
			),
			array(),
			array(),
			array( $expected_bb )
		);
		self::assertIsString( $html );
		self::assertStringContainsString( '<p class="description" data-ran-booster-provider-trust-notice>' . $expected_bb . '</p>', $html );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads these parameters as local template variables.
	private function render_provider_page( ?string $trust_notice, string $provider_view, string $provider_task = 'status', string $requested_repository_id = '' ): string {
		$provider = array(
			'code'             => null === $trust_notice ? 'gh' : 'bb',
			'label'            => null === $trust_notice ? 'GitHub' : 'Bitbucket Cloud',
			'owner_label'      => 'Owner',
			'trust_notice'     => $trust_notice,
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Access token',
					'short_label'        => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
					'description'        => '',
				),
			),
			'webhook_setup'    => null,
			'capabilities'     => array(
				'webhooks'          => true,
				'credentials'       => true,
				'webhook_lifecycle' => false,
			),
		);

		$github_supplier                     = null;
		$webhook_rotation_notice             = null;
		$activity_url                        = '/wp-admin/admin.php?page=ran-booster&tab=activity';
		$credential_management_description   = 'Manage saved credentials.';
		$add_credential_url                  = '/wp-admin/admin.php?page=ran-booster&tab=bb&view=credentials&add_credential=1';
		$credential_form                     = array(
			'open'          => false,
			'draft'         => false,
			'id'            => '',
			'label'         => '',
			'kind'          => 'token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
		);
		$credentials_url                     = '/wp-admin/admin.php?page=ran-booster&tab=bb&view=credentials';
		$delete_webhook_interaction_values   = '{}';
		$empty_repository_description        = 'No repositories.';
		$install_plugin_url                  = '/wp-admin/admin.php?page=ran-booster-plugins&action=create';
		$install_theme_url                   = '/wp-admin/admin.php?page=ran-booster-themes&action=create';
		$manual_setup_description            = 'Manual setup.';
		$overview_url                        = '/wp-admin/admin.php?page=ran-booster&tab=bb';
		$provider_instructions_label         = 'Provider docs';
		$provider_list_action_url            = '/wp-admin/admin.php';
		$provider_return_url                 = $overview_url;
		$repository_list_url                 = $overview_url . '&panel=repositories';
		$repository_row_count_label          = '0 repositories';
		$repository_view                     = 'branch';
		$repository_webhook_description      = 'Managed repositories.';
		$secret_management_description       = 'Manage signing secrets.';
		$secrets_url                         = '/wp-admin/admin.php?page=ran-booster&tab=bb&view=signing-secrets';
		$webhook_endpoint                    = 'https://example.test/wp-json/ran-booster/v1/webhooks/bb';
		$webhook_operations_url              = 'https://example.test/docs/webhooks';
		$has_credential_settings             = true;
		$has_webhook_settings                = true;
		$provider_has_webhook_settings       = true;
		$repository_inventory_available      = true;
		$repository_integration_available    = false;
		$storage_unavailable                 = false;
		$file_mods_disabled                  = false;
		$webhook_assistance_provider_capable = false;
		$webhook_assistance_site_ready       = true;
		$webhook_has_hard_failure            = false;
		$credential_row_count                = 0;
		$ready_webhook_profile_count         = 0;
		$webhook_row_count                   = 0;
		$webhook_secret_limit                = 20;
		$webhook_at_capacity                 = false;
		$webhook_owner_scope                 = false;
		$credential_scopes                   = array();
		$credential_sort_urls                = array();
		$package_type_labels                 = array(
			'plugin' => 'Plugin',
			'theme'  => 'Theme',
		);
		$provider_mutation_fields            = array();
		$repository_view_request_urls        = array();
		$repository_view_urls                = array();
		$task_request_urls                   = array();
		$task_urls                           = array();
		$webhook_sort_urls                   = array();
		$pagination                          = array(
			'item_count_label' => '0 items',
			'page_label'       => 'Page 1 of 1',
			'current'          => 1,
			'pages'            => 1,
			'per_page'         => 20,
			'action_url'       => $provider_list_action_url,
			'hidden_fields'    => array(),
			'previous_url'     => '',
			'next_url'         => '',
			'page_size'        => false,
		);
		$credential_pagination               = $pagination;
		$webhook_pagination                  = $pagination;
		$provider_list_state                 = array(
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => 20,
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'search'   => '',
		);
		$credential_list                     = array(
			'rows'    => array(),
			'total'   => 0,
			'pages'   => 1,
			'current' => 1,
		);
		$webhook_list                        = $credential_list;
		$credential_summary                  = array(
			'tone'        => 'neutral',
			'status'      => 'None saved',
			'heading'     => 'No credentials saved',
			'description' => 'Add one for private repositories.',
		);
		$webhook_summary                     = array(
			'tone'        => 'neutral',
			'status'      => 'None saved',
			'heading'     => 'No signing secrets saved',
			'description' => 'Add one for webhooks.',
		);
		$repository_integration_summary      = array(
			'release_packages'                 => 0,
			'release_workflows_needing_review' => 0,
		);
		$selected_repository_row             = null;
		$webhook_setup                       = null;
		$public_lookup_profile               = null;
		$repository_table_rows               = array();
		$webhook_site_reasons                = array();
		$webhook_management                  = null;
		$webhook_profiles                    = array();
		$managed_repositories                = array(
			'owners'       => array(),
			'repositories' => array(),
		);
		$status_summary_renderer             = new AdminStatusSummaryRenderer();
		$repository_detail_renderer          = new RepositoryDetailRenderer();
		$repository_table_renderer           = new RepositoryTableRenderer();
		$provider_management_table_renderer  = new ProviderManagementTableRenderer();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';

		return (string) ob_get_clean();
	}

	private function render_modals( string $code, string $label, ?string $trust_notice ): string {
		$has_credential_settings = true;
		$has_webhook_settings    = false;
		$file_mods_disabled      = false;
		$provider                = array(
			'code'             => $code,
			'label'            => $label,
			'trust_notice'     => $trust_notice,
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Access token',
					'short_label'        => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(),
		);
		$webhook_profiles        = array();
		$credentials_url         = '/wp-admin/admin.php?page=ran-booster&tab=' . $code . '&view=credentials';
		$credential_form         = array(
			'open'          => true,
			'draft'         => false,
			'id'            => '',
			'label'         => '',
			'kind'          => 'token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';

		return (string) ob_get_clean();
	}
}
