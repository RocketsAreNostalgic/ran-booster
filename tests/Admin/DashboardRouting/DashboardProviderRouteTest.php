<?php
/**
 * Dashboard provider tab views, repository projections, readiness conflict resolution, check-now replays, and signing secrets tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageEditCheckCoordinator;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderRepositoryInventoryPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\Admin\RoutingDashboard;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RuntimeException;

final class DashboardProviderRouteTest extends DashboardIndexRoutingTestCase {

	private const array REPOSITORIES_QUERY = array(
		'tab'   => 'bb',
		'panel' => 'repositories',
	);

	public function test_provider_tab_builds_only_the_selected_provider_settings(): void {
		$data = $this->index_data( array( 'tab' => 'bb' ) );

		self::assertSame( 'bb', $data['tab'] );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame( 'bb', $data['selected_provider'] );
		self::assertSame( 'Bitbucket', $data['provider']['label'] );
		self::assertSame( array( false, false, true, false, false, false ), array_column( $data['tabs'], 'active' ) );
		self::assertArrayNotHasKey( 'onboarding', $data );
	}

	public function test_provider_route_selects_focused_views_tasks_and_bounded_list_state(): void {
		$data = $this->index_data(
			array(
				'tab'             => 'bb',
				'view'            => 'signing-secrets',
				'panel'           => 'push-to-deploy',
				'repository_view' => 'releases',
				's'               => ' workspace ',
				'scope'           => 'owner',
				'status'          => 'ready',
				'orderby'         => 'usage',
				'order'           => 'desc',
			)
		);

		self::assertSame( 'signing-secrets', $data['provider_view'] );
		self::assertSame( 'push-to-deploy', $data['provider_task'] );
		self::assertArrayNotHasKey( 'repository_view', $data );
		self::assertSame(
			array(
				'search'   => 'workspace',
				'kind'     => '',
				'scope'    => 'owner',
				'status'   => 'ready',
				'orderby'  => 'usage',
				'order'    => 'desc',
				'paged'    => 1,
				'per_page' => 20,
			),
			$data['provider_list_state']
		);

		$_GET['orderby'] = 'unknown';
		unset( $_GET['view'], $_GET['panel'], $_GET['repository_view'] );
		$fallback = $this->dashboard( $this->missing_secrets() )->get_index()['data'];

		self::assertSame( 'overview', $fallback['provider_view'] );
		self::assertSame( 'repositories', $fallback['provider_task'] );
		self::assertArrayNotHasKey( 'repository_view', $fallback );
		self::assertSame( 'name', $fallback['provider_list_state']['orderby'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function unknown_route_requests(): array {
		return array(
			'old logging slug'               => array( 'troubleshooting', array( 'panel' => 'debug-capture' ) ),
			'retired activity alias'         => array( 'troubleshooting', array( 'panel' => 'deployment-activity' ) ),
			'guessed troubleshooting panel'  => array( 'troubleshooting', array( 'panel' => 'invalid' ) ),
			'empty troubleshooting panel'    => array( 'troubleshooting', array( 'panel' => '' ) ),
			'array troubleshooting panel'    => array( 'troubleshooting', array( 'panel' => array( 'diagnostics' ) ) ),
			'removed status provider panel'  => array( 'bb', array( 'panel' => 'status' ) ),
			'removed webhook-receiver panel' => array( 'bb', array( 'panel' => 'webhook-receiver' ) ),
			'old webhook receiver slug'      => array( 'bb', array( 'panel' => 'setup' ) ),
			'invalid provider panel'         => array( 'bb', array( 'panel' => 'secrets' ) ),
			'old signing secrets slug'       => array( 'bb', array( 'view' => 'secrets' ) ),
			'unknown provider view'          => array( 'bb', array( 'view' => 'unknown' ) ),
			'markup in the slug'             => array( 'bb', array( 'panel' => '<script>alert(1)</script>' ) ),
		);
	}

	/** @param array<string, mixed> $query */
	#[DataProvider( 'unknown_route_requests' )]
	public function test_unknown_panel_or_view_is_a_closed_not_found_result( string $tab, array $query ): void {
		$data = $this->index_data( array_merge( array( 'tab' => $tab ), $query ), $this->throwing_secrets(), provider_credentials: true );

		self::assertTrue( $data['route_not_found'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
		foreach ( array( 'tab_view', 'troubleshooting_panel', 'troubleshooting', 'provider_view', 'provider_task', 'repository_view' ) as $key ) {
			self::assertArrayNotHasKey( $key, $data, $key );
		}

		self::assert_html_fragments(
			$this->render_view( 'index.php', $data ),
			array(
				'<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Page not found.</p></div>',
				'class="notice notice-error inline ',
				'<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions><a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview">Back to Overview</a></div>',
			),
			array( '<script', 'alert(1)', 'debug-capture' )
		);
	}

	/** @return array<string, array{string, array<string, string>}> */
	public static function known_route_requests(): array {
		return array(
			'troubleshooting logging'    => array( 'troubleshooting', array( 'panel' => 'logging' ) ),
			'provider signing secrets'   => array( 'bb', array( 'view' => 'signing-secrets' ) ),
			'provider credentials'       => array( 'bb', array( 'view' => 'credentials' ) ),
			'provider push-to-deploy'    => array( 'bb', array( 'panel' => 'push-to-deploy' ) ),
			'provider repositories view' => array(
				'bb',
				array(
					'panel'           => 'repositories',
					'repository_view' => 'releases',
				),
			),
		);
	}

	/** @param array<string, string> $query */
	#[DataProvider( 'known_route_requests' )]
	public function test_known_panels_and_views_are_not_reported_as_not_found( string $tab, array $query ): void {
		$data = $this->index_data( array_merge( array( 'tab' => $tab ), $query ), provider_credentials: true );
		self::assertArrayNotHasKey( 'route_not_found', $data, (string) wp_json_encode( $query ) );
	}

	/** @return array<string, array{string, bool, bool, bool}> */
	public static function native_credential_failure_scenarios(): array {
		return array(
			'native'   => array( '', false, true, true ),
			'missing'  => array( 'missing', false, true, false ),
			'htmx'     => array( '', true, true, false ),
			'no-error' => array( '', false, false, false ),
		);
	}

	#[DataProvider( 'native_credential_failure_scenarios' )]
	public function test_native_credential_failure_is_rendered_once_with_the_open_form( string $id, bool $is_htmx, bool $has_error, bool $shows_inline ): void {
		$_GET                      = array(
			'tab'  => 'bb',
			'view' => 'credentials',
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['ran_booster']      = array(
			'action'   => 'save-access-profile',
			'provider' => 'bb',
			'id'       => $id,
			'label'    => 'Draft label',
			'kind'     => 'api-key',
			'secret'   => 'NEVER-REDISPLAY',
		);
		if ( $is_htmx ) {
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
		}

		$dashboard           = $this->rendering_dashboard( $this->missing_secrets() );
		$dashboard->messages = array(
			array(
				'type'    => 'warning',
				'message' => 'Unrelated warning.',
			),
			array(
				'type'     => 'success',
				'feedback' => 'credential_test',
				'message'  => 'Unrelated success.',
			),
		);
		if ( $has_error ) {
			array_unshift(
				$dashboard->messages,
				array(
					'type'    => 'error',
					'code'    => 'ran_booster_credentials_error',
					'message' => 'Enter a label & try again.',
				)
			);
		}
		try {
			$html = $this->capture_output( static fn () => $dashboard->get_index() );
		} finally {
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'] );
		}

		$xpath = $this->xpath_of( $html );
		$error = '//*[@id="ran-booster-access-profile-error"]';

		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form/*[1][@id="ran-booster-access-profile-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//*[@id="ran-booster-access-modal-title"]/../following-sibling::form/*[1][@id="ran-booster-access-profile-error"])' ) );
		self::assertSame( $shows_inline ? 1.0 : 0.0, $xpath->evaluate( 'count(' . $error . '[not(@hidden)])' ) );
		self::assertSame( $shows_inline ? 'Enter a label & try again.' : '', trim( (string) $xpath->evaluate( 'string(' . $error . ')' ) ) );
		self::assertSame( $shows_inline ? 1.0 : 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form[@aria-describedby="ran-booster-access-profile-error"])' ) );
		self::assertSame( $has_error ? 1.0 : 0.0, $xpath->evaluate( 'count(//p[text()="Enter a label & try again."])' ) );
		self::assert_html_fragments( $html, array( 'Unrelated warning.', 'Unrelated success.' ), array( 'NEVER-REDISPLAY' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(concat(" ", normalize-space(@class), " "), " notice-success ")]/descendant::p[text()="Unrelated success."])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-feedback-key="credential_test"])' ) );
		if ( $shows_inline ) {
			self::assertSame( 'Draft label', $xpath->evaluate( 'string(//input[@name="ran_booster[label]"]/@value)' ) );
			self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[secret]"]/@value)' ) );
		}
	}

	public function test_provider_route_renders_the_prepared_accessible_filtered_and_paginated_outcome(): void {
		$_GET         = array(
			'tab'      => 'bb',
			'view'     => 'credentials',
			's'        => 'Credential',
			'kind'     => 'api-key',
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => '20',
		);
		$make_profile = static fn ( string $id, string $label, string $kind ): array => array(
			'id'            => $id,
			'label'         => $label,
			'kind'          => $kind,
			'configuration' => array(),
			'source'        => 'file',
			'configured'    => true,
		);
		$profiles     = array();
		for ( $index = 1; $index <= 21; ++$index ) {
			$profiles[ 'profile-' . $index ] = $make_profile( 'profile-' . $index, sprintf( 'Credential %02d', $index ), 'api-key' );
		}
		$profiles['filtered-canary'] = $make_profile( 'filtered-canary', 'Filtered canary', 'other' );
		$secrets                     = $this->createStub( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( '/unused/test-secrets.php' );
		$secrets->method( 'credential_profiles' )->willReturnCallback( static fn ( ProviderCode|string $provider ): array => 'bb' === (string) $provider ? $profiles : array() );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );

		$dashboard = $this->dashboard( $secrets, provider_credentials: true );
		$dashboard->set_credential_validation_feedback( 'bb', 'profile-01', null, 'The repository provider rejected this credential.' );
		$data = $dashboard->get_index()['data'];
		self::assertSame(
			array(
				'provider' => 'bb',
				'id'       => 'profile-01',
				'message'  => null,
				'error'    => 'The repository provider rejected this credential.',
			),
			$data['credential_validation_feedback']
		);

		$html = $this->render_view( 'provider.php', $data );
		self::assertMatchesRegularExpression( '/<header[^>]*ran-booster-identity-header[^>]*>.*?ran-booster-identity-mark.*?<h2 id="ran-booster-provider-heading"[^>]*>Credentials<\/h2>/s', $html );
		self::assert_html_fragments(
			$html,
			array( '<h2 id="ran-booster-provider-heading"', 'aria-labelledby="ran-booster-provider-heading"', '<th scope="col">', 'Page 1 of 2', '>Credential 01</strong>', '>Credential 20</strong>', 'paged=2', 'data-ran-booster-card="provider"' ),
			array( '>Credential 21</strong>', 'Filtered canary', 'profile-21' )
		);

		// Provider list views use the outer section as a Card host.
		$collection_pattern = '/<div class="ran-booster-collection">\s*<div class="ran-booster-collection__toolbar">\s*<form class="ran-booster-provider-list-controls" method="get"[\s\S]*?<\/form>\s*<\/div>\s*<div class="ran-booster-data-table-wrap" role="region" tabindex="0" aria-label="[^"]+">\s*<table [\s\S]*?<\/table>\s*<\/div>\s*<div class="ran-booster-provider-table-navigation">/';
		foreach ( array( array( 'gh', 'credentials', true ), array( 'bb', 'credentials', true ), array( 'gh', 'signing-secrets', true ), array( 'bb', 'signing-secrets', true ), array( 'gh', 'overview', false ), array( 'other', 'credentials', true ) ) as list( $code, $view, $expected ) ) {
			$case_data                     = $data;
			$case_data['provider']['code'] = $code;
			$case_data['provider_view']    = $view;
			$rendered                      = $this->render_view( 'provider.php', $case_data );
			self::assertSame( $expected ? 1 : 0, preg_match( '/<section class="ran-booster-page-shell ran-booster-provider[^>]*data-ran-booster-card="provider"/', $rendered ) );
			if ( in_array( $view, array( 'credentials', 'signing-secrets' ), true ) ) {
				self::assertMatchesRegularExpression( $collection_pattern, $rendered, 'The ' . $view . ' filters, table and pagination must share one collection frame.' );
			}
			if ( 'credentials' === $view ) {
				self::assert_html_fragments( $rendered, array( '<form class="ran-booster-provider-list-controls" method="get"', '<th scope="col">', 'Page 1 of 2' ) );
			}
		}

		$_GET['replace_credential'] = 'profile-21';
		self::assert_html_fragments(
			$this->render_view( 'provider.php', $this->dashboard( $secrets, provider_credentials: true )->get_index()['data'] ),
			array( 'Page 2 of 2', '>Credential 21</strong>', 'data-id="profile-21"' )
		);

		$_GET['replace_credential'] = 'unknown-profile';
		self::assert_html_fragments(
			$this->render_view( 'provider.php', $this->dashboard( $secrets, provider_credentials: true )->get_index()['data'] ),
			array( 'Page 1 of 2' ),
			array( 'data-id="unknown-profile"' )
		);
	}

	public function test_provider_route_renders_anormalized_repository_selection(): void {
		$data = $this->index_data(
			self::REPOSITORIES_QUERY + array( 'repository' => 'repo-route' ),
			plugins: $this->plugin_repository(
				array(
					'plugin/route.php'     => $this->managed_package( 'plugin/route.php', 'Route Plugin', 'repo-route', PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/route' ),
					'plugin/automatic.php' => $this->managed_package( 'plugin/automatic.php', 'Automatic Plugin', 'repo-automatic', provider: 'bb', policy: DeploymentPolicy::AUTOMATIC, repository: 'workspace/automatic' ),
				)
			),
			provider_credentials: true
		);

		self::assertSame( 'repo-route', $data['requested_repository_id'] );
		self::assertSame( 'repo-route', $data['selected_repository_row']['repository_id'] );
		self::assertSame( 'attention', $data['webhook_summary']['tone'] );
		self::assertStringContainsString( 'Automatic branch deployments require a webhook secret', $data['webhook_summary']['description'] );
		self::assert_html_fragments(
			$this->render_view( 'provider.php', $data ),
			array( 'Packages (1)', 'Push-to-Deploy', 'ran-booster-repository-detail__layout', 'ran-booster-repository-detail__sidebar', 'Repository summary', 'workspace/route' ),
			array( 'Integration status', 'data-ran-booster-repository-view=', 'Back to repositories', 'Management history', 'data-ran-booster-provider-repository-filter', 'Repository access', 'Public repository lookup', 'data-ran-booster-provider-task="status"', 'ran-booster-provider__footer' )
		);
	}

	/** @return iterable<string, array{string}> */
	public static function release_repository_route_ids(): iterable {
		yield 'trailing whitespace' => array( 'repo-id ' );
		yield 'query delimiters and surrounding whitespace' => array( ' repo&+=#%/ ' );
	}

	#[DataProvider( 'release_repository_route_ids' )]
	public function test_release_repository_manage_link_preserves_the_provider_id( string $repository_id ): void {
		$_GET      = self::REPOSITORIES_QUERY;
		$plugins   = $this->plugin_repository( array( $this->managed_package( 'plugin/route.php', 'Route Plugin', $repository_id, PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/route' ) ) );
		$dashboard = $this->dashboard( $this->createStub( SecretsFile::class ), plugins: $plugins, provider_credentials: true );
		$list      = $dashboard->get_index()['data'];
		self::assertCount( 1, $list['repository_table_rows'] );
		$row = $list['repository_table_rows'][0];
		self::assertSame( 'release_asset', $row['source_key'] );
		self::assertNotSame( '', $row['detail_url'] );

		// Follow the generated link through the same query decoding as a GET request.
		$query = $this->query_args_from_url( $row['detail_url'] );
		self::assertSame( $repository_id, $query['repository'] ?? null );

		$_GET   = $query;
		$detail = $dashboard->get_index()['data'];
		self::assertSame( $repository_id, $detail['requested_repository_id'] );
		self::assertSame( $repository_id, $detail['selected_repository_row']['repository_id'] ?? null );
		self::assertSame( 'workspace/route', $detail['selected_repository_row']['repository'] ?? null );
		self::assertSame( $repository_id, $this->query_args_from_url( $detail['provider_return_url'] )['repository'] ?? null );
	}

	/** @return iterable<string, array{string}> */
	public static function opaque_repository_link_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[DataProvider( 'opaque_repository_link_ids' )]
	public function test_package_push_link_selects_the_exact_repository_id( string $repository_id ): void {
		$plugins = $this->plugin_repository(
			array(
				$this->managed_package( 'plugin/exact.php', 'Exact', $repository_id, provider: 'bb', repository: 'workspace/exact' ),
				$this->managed_package( 'plugin/other.php', 'Other', 'repo-id', provider: 'bb', repository: 'workspace/other' ),
			)
		);
		$url     = PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'bb', $repository_id );
		self::assertIsString( $url );
		$query = $this->query_args_from_url( $url, 'ran-booster-repository-webhook-heading' );
		self::assertArrayNotHasKey( 'repository_view', $query );

		$data = $this->index_data( $query, $this->createStub( SecretsFile::class ), plugins: $plugins, provider_credentials: true );
		self::assertSame( $repository_id, $data['selected_repository_row']['repository_id'] ?? null );
		self::assertSame( 'workspace/exact', $data['selected_repository_row']['repository'] ?? null );
		self::assertArrayNotHasKey( 'route_not_found', $data );
	}

	public function test_repository_detail_does_not_invoke_removed_release_sections_hook(): void {
		$data = $this->index_data(
			self::REPOSITORIES_QUERY + array(
				'repository'      => 'repo-route',
				'repository_view' => 'releases',
			),
			plugins: $this->plugin_repository( array( 'plugin/route.php' => $this->managed_package( 'plugin/route.php', 'Route Plugin', 'repo-route', PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/route' ) ) ),
			provider_credentials: true
		);

		$release_hook_called = false;
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_repository_release_sections'][] = static function () use ( &$release_hook_called ): void {
			$release_hook_called = true;
		};
		$html = $this->render_view( 'provider.php', $data );

		self::assertArrayNotHasKey( 'route_not_found', $data );
		self::assertArrayNotHasKey( 'repository_view', $data );
		self::assertFalse( $release_hook_called );
		self::assert_html_fragments( $html, array( 'Packages (1)', 'Push-to-Deploy' ) );
	}

	public function test_provider_repository_projection_unifies_package_types_and_sources_by_stable_identity(): void {
		$data = $this->index_data(
			self::REPOSITORIES_QUERY,
			plugins: $this->plugin_repository( array( $this->managed_package( 'plugin/shared.php', 'Shared Plugin', 'repo-shared', provider: 'bb', repository: 'workspace/shared', subdirectory: 'packages/plugin' ) ) ),
			themes: $this->theme_repository( array( $this->managed_package( 'shared-theme', 'Shared Theme', 'repo-shared', PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/shared' ) ) ),
			provider_credentials: true
		);

		self::assertCount( 1, $data['provider_repositories']['repositories'] );
		$repository = $data['provider_repositories']['repositories'][0];
		self::assertSame( 'repo-shared', $repository['repository_id'] );
		self::assertSame( 'mixed', $repository['source'] );
		self::assertSame( array( 'plugin/shared.php' ), $repository['branch_package_references'] );
		self::assertSame( array( 'plugin', 'theme' ), array_column( $repository['package_summaries'], 'type' ) );
		self::assertSame( 'packages/plugin', $repository['package_summaries'][0]['subdirectory'] );
		self::assertCount( 1, $data['managed_webhook_repositories']['repositories'] );
		self::assertSame( 'branch', $data['managed_webhook_repositories']['repositories'][0]['source'] );
		self::assertSame( 'Conflicting sources', $data['repository_table_rows'][0]['source_label'] );
	}

	public function test_provider_repository_projection_uses_network_package_settings_urls_on_multisite(): void {
		$this->set_multisite( true );
		$data = $this->index_data(
			self::REPOSITORIES_QUERY,
			plugins: $this->plugin_repository( array( $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repo-example', provider: 'bb' ) ) ),
			provider_credentials: true
		);

		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$data['provider_repositories']['repositories'][0]['package_summaries'][0]['settings_url']
		);
	}

	public function test_provider_repository_projection_keeps_webhook_settings_url_when_release_precedes_branch(): void {
		$release_packages = array();
		for ( $index = 1; $index <= 20; ++$index ) {
			$release_packages[] = $this->managed_package( 'release-shared-' . $index . '.php', 'Release Shared ' . $index, 'repo-shared', PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/shared' );
		}

		$data       = $this->index_data(
			self::REPOSITORIES_QUERY,
			plugins: $this->plugin_repository( $release_packages ),
			themes: $this->theme_repository( array( $this->managed_package( 'branch-shared', 'Branch Shared', 'repo-shared', policy: DeploymentPolicy::AUTOMATIC, provider: 'bb', repository: 'workspace/shared' ) ) ),
			provider_credentials: true
		);
		$repository = $data['provider_repositories']['repositories'][0];

		self::assertSame( 'mixed', $repository['source'] );
		self::assertSame( 'https://example.test/workspace/shared/settings/hooks', $repository['webhook_settings_url'] );
		self::assertTrue( $repository['has_automatic_branch_consumer'] );
		self::assertCount( 20, $repository['package_summaries'] );
		self::assertSame( 1, $repository['package_summaries_omitted'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $data );
	}

	public function test_provider_repository_projection_fails_closed_for_conflicting_stable_identity(): void {
		$data = $this->index_data(
			self::REPOSITORIES_QUERY,
			plugins: $this->plugin_repository(
				array(
					$this->managed_package( 'plugin/one.php', 'One', 'repo-conflict', provider: 'bb', repository: 'workspace/one' ),
					$this->managed_package( 'plugin/two.php', 'Two', 'repo-conflict', provider: 'bb', repository: 'workspace/two' ),
					$this->managed_package( 'plugin/three.php', 'Three', 'repo-three', provider: 'bb', repository: 'workspace/shared-locator' ),
					$this->managed_package( 'plugin/four.php', 'Four', 'repo-four', provider: 'bb', repository: 'workspace/shared-locator' ),
				)
			),
			provider_credentials: true
		);

		self::assertCount( 3, $data['repository_table_rows'] );
		$linked = array();
		$rows   = array_column( $data['repository_table_rows'], null, 'repository_id' );
		foreach ( $rows as $row ) {
			self::assertTrue( $row['historical'] );
			self::assertSame( array(), $row['actions'] );
			self::assertSame( '', $row['repository_url'] );
			self::assertSame( 'Repository identity conflict', $row['statuses'][0]['label'] );
			self::assertSame( 'These packages disagree about this repository\'s name or ID.', $row['consequence'] );
			$linked[ $row['repository_id'] ] = array_column( $row['identity_packages'], 'display_name' );
		}
		// One ID under two names lists both packages; two IDs under one name link each row to the other's package too.
		self::assertSame(
			array(
				'repo-conflict' => array( 'One', 'Two' ),
				'repo-four'     => array( 'Four', 'Three' ),
				'repo-three'    => array( 'Four', 'Three' ),
			),
			$linked
		);
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Ftwo.php', $rows['repo-conflict']['identity_packages'][1]['settings_url'] );

		$html = $this->capture_output( static fn () => ( new RepositoryTableRenderer() )->render( 'heading', array_values( $data['repository_table_rows'] ) ) );
		self::assertMatchesRegularExpression( '#<li><a href="[^"]+package=plugin%2Ftwo\.php">Two</a></li>#', $html );
		self::assert_html_fragments( $html, array( 'id="' . RepositoryTableRenderer::anchor( 'repo-three' ) . '"' ), array( 'Manage repository' ) );
	}

	/** @return array<string, array{?string, ?string, ?string, bool, string, array<string, string>}> */
	public static function conditional_confirm_cases(): array {
		return array(
			'current'           => array( 'Owner/Example', 'repo-42', null, true, 'verified', self::confirm_result( 'current' ) ),
			'renamed same ID'   => array( 'owner/renamed', 'repo-42', null, true, 'verified', self::confirm_result( 'renamed', 'owner/renamed' ) ),
			'recreated repo'    => array( 'owner/example', 'repo-99', 'repository_identity_changed', false, 'repository_changed', self::confirm_result( 'different', 'owner/example', 'repo-99' ) ),
			'padded ID differs' => array( 'owner/example', 'repo-42 ', 'repository_identity_changed', false, 'repository_changed', self::confirm_result( 'different', 'owner/example', 'repo-42 ' ) ),
			'lookup failure'    => array( null, null, 'repository_identity_changed', false, 'repository_changed', self::confirm_result( 'unavailable' ) ),
		);
	}

	/** @param array<string, string> $expected_confirm */
	#[DataProvider( 'conditional_confirm_cases' )]
	public function test_combined_check_now_runs_conditional_confirm_and_replays_from_transient( ?string $locator, ?string $repository_id, ?string $prepare_failure, bool $has_conflict, string $expected_branch, array $expected_confirm ): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$package   = $this->example_package();
		$provider  = new DashboardRepositoryConfirmProvider( $locator, $repository_id, $prepare_failure );
		$dashboard = $this->confirm_dashboard( $provider, $package, $has_conflict );
		$_GET      = $this->branch_check_query( $package, '0000000000000002' );

		$first = $dashboard->get_plugins();
		self::assertSame( 'packages/edit', $first['view'] );
		self::assertSame( $expected_branch, $first['data']['repository_branch_check_outcome'] );
		self::assertSame( $expected_confirm, $first['data']['repository_confirm_result'] );
		self::assertSame( 1, $provider->resolve_calls );
		self::assertSame( 'owner/example', $provider->request?->locator );

		// Reloading the exact same token replays both branch outcome and confirm result without repeating remote calls.
		$replayed = $dashboard->get_plugins();
		self::assertSame( $expected_branch, $replayed['data']['repository_branch_check_outcome'] );
		self::assertSame( $expected_confirm, $replayed['data']['repository_confirm_result'] );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->resolve_calls );

		// A new request token under the same nonce asks the provider again.
		$_GET = $this->branch_check_query( $package, '0000000000000003' );
		$dashboard->get_plugins();
		self::assertSame( 2, $provider->prepare_calls );
		self::assertSame( 2, $provider->resolve_calls );
	}

	/** @return array<string, array{string, ?string, bool, ?string}> */
	public static function check_now_skip_confirm_cases(): array {
		return array(
			'healthy package' => array( 'repo-42', null, false, 'verified' ),
			'auth rejected'   => array( 'repo-99', 'credential_rejected', true, null ),
			'rate limited'    => array( 'repo-99', 'rate_limited', true, null ),
			'unreachable'     => array( 'repo-99', 'http_5xx', true, null ),
			'not found 404'   => array( 'repo-99', 'repository_not_found_or_no_access', true, null ),
		);
	}

	#[DataProvider( 'check_now_skip_confirm_cases' )]
	public function test_check_now_skips_identity_lookup_when_healthy_or_on_non_identity_failures( string $repository_id, ?string $prepare_failure, bool $has_conflict, ?string $expected_branch ): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$package   = $this->example_package();
		$provider  = new DashboardRepositoryConfirmProvider( 'owner/example', $repository_id, $prepare_failure );
		$dashboard = $this->confirm_dashboard( $provider, $package, $has_conflict );
		$_GET      = $this->branch_check_query( $package, '0000000000000001' );

		$result = $dashboard->get_plugins();
		self::assertSame( 'packages/edit', $result['view'] );
		if ( null !== $expected_branch ) {
			self::assertSame( $expected_branch, $result['data']['repository_branch_check_outcome'] );
		}
		self::assertNull( $result['data']['repository_confirm_result'] );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 0, $provider->resolve_calls );
	}

	public function test_check_now_gates_args_on_manage_options_and_releases_identity_check_uses_signed_get_landing_and_replay_cache(): void {
		$provider = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99' );
		$branch   = $this->example_package();
		$release  = $this->example_package( PackageSource::RELEASE_ASSET );

		// Without manage_options the package page offers no Check now args and no removed confirm args.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$_GET   = array( 'package' => 'example/example.php' );
		$result = $this->confirm_dashboard( $provider, $branch )->get_plugins();
		self::assertSame( 'packages/edit', $result['view'] );
		self::assertArrayNotHasKey( 'repository_confirm_args', $result['data'] );
		self::assertNull( $result['data']['repository_branch_check_args'] );

		// Releases GET landing requires manage_options, RELEASE_ASSET source, valid signed nonce, and skips healthy packages.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$identity_action = ReleaseManagementControls::release_identity_check_nonce_action( 'plugin', 'example/example.php', 1, 'aaaaaaaaaaaaaaaa' );
		$_GET            = array(
			'package'                             => 'example/example.php',
			'ran_booster_release_identity_check'  => 'aaaaaaaaaaaaaaaa',
			'_ran_booster_release_identity_nonce' => \RAN\wp_create_nonce( $identity_action ),
		);
		self::assertNull( $this->confirm_dashboard( $provider, $release )->get_plugins()['data']['repository_confirm_result'], 'Healthy Releases package makes zero identity lookup requests.' );
		self::assertNull( $this->confirm_dashboard( $provider, $branch, has_conflict: true )->get_plugins()['data']['repository_confirm_result'], 'Branch package ignores release identity check args.' );
		$plugins     = $this->plugin_repository( array( $branch ), $branch );
		$themes      = $this->theme_repository();
		$presenter   = $this->provider_settings_presenter( new ProviderRegistry( array( $provider ) ), $this->throwing_secrets(), $plugins, $themes );
		$coordinator = new PackageEditCheckCoordinator( $presenter->branch_checks(), $presenter->inventory(), $plugins, $themes );
		self::assertNull( $coordinator->release_identity_check( $branch, 'plugin', true ), 'Coordinator also rejects branch packages for release identity checks.' );
		self::assertSame( 0, $provider->resolve_calls );

		// Releases with repository_identity_conflict runs lookup once and replays from the 1-hour cache.
		$expected_different = self::confirm_result( 'different', 'owner/example', 'repo-99' );
		$conflicted_release = $this->confirm_dashboard( $provider, $release, has_conflict: true );
		self::assertSame( $expected_different, $conflicted_release->get_plugins()['data']['repository_confirm_result'] );
		self::assertSame( $expected_different, $conflicted_release->get_plugins()['data']['repository_confirm_result'], 'Reload replays from cache.' );
		self::assertSame( 1, $provider->resolve_calls );

		// Without manage_options, Releases GET landing never runs lookup.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assertNull( $conflicted_release->get_plugins()['data']['repository_confirm_result'] );
		self::assertSame( 1, $provider->resolve_calls );
	}

	public function test_superseded_branch_check_replay_discards_cached_different_confirm_and_does_not_disable_actions(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);

		$package          = $this->example_package();
		$evidence         = new DashboardBranchCheckEvidenceStore();
		$provider         = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', 'repository_identity_changed' );
		$release_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', revision: $package->get_source_revision() ) ) );
		$dashboard        = $this->dashboard(
			new SecretsFile( null, array(), ShippedSecretPolicyCatalog::create(), new InMemorySiteKeyStore( 'provider-route-unconfigured' ) ),
			plugins: $this->plugin_repository( array( $package ), $package ),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence,
			release_management: $release_controls
		);
		$_GET             = array( 'page' => 'ran-booster-plugins' ) + $this->branch_check_query( $package, '000000000000abcd' );

		$initial = $dashboard->get_plugins();
		self::assertSame( 'packages/edit', $initial['view'] );
		self::assertSame( 'different', $initial['data']['repository_confirm_result']['outcome'] ?? null );
		self::assertSame( 1, $provider->resolve_calls );

		// Newer stored verified evidence supersedes the earlier replayed check.
		$evidence->begin_check( 'plugin', $package, null );
		$evidence->record( 'plugin', $package, null, 'verified' );

		$replayed = $dashboard->get_plugins();
		self::assertSame( 'packages/edit', $replayed['view'] );
		self::assertTrue( $replayed['data']['package_branch_check_evidence_projection']['replay_superseded'] ?? false );
		self::assertNull( $replayed['data']['repository_confirm_result'], 'Superseded replay must discard the cached different confirmation.' );
		self::assertSame( 1, $provider->resolve_calls, 'Superseded replay must not trigger another remote lookup.' );

		$html              = $this->render_view( 'packages/edit.php', $replayed['data'] );
		$releases_tab_html = $this->capture_output(
			static fn () => $release_controls->render_advanced_source_section(
				'edit',
				'plugin',
				'release_asset',
				new PackageProjection( 'branch', 'plugin', $package->get_source_revision() ),
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php'
			)
		);

		self::assert_html_fragments( $html, array( 'data-update-can-run="1"' ), array( 'id="ran-booster-repository-confirm-result"', 'data-ran-booster-repository-changed="1"' ) );
		self::assert_html_fragments( $releases_tab_html, array( 'data-ran-booster-use-releases-ready="true"' ), array( 'data-ran-booster-repository-changed="1"' ) );
	}

	public function test_branch_readiness_names_the_packages_that_disagree_about_the_repository(): void {
		$packages  = array(
			$this->managed_package( 'plugin/old.php', 'Old Install', 'repo-old', repository: 'owner/repo' ),
			$this->managed_package( 'plugin/new.php', 'New Install', 'repo-new', repository: '/Owner/Repo/' ),
			$this->managed_package( 'plugin/elsewhere.php', 'Elsewhere', 'repo-old', PackageSource::RELEASE_ASSET, repository: 'owner/moved' ),
			$this->managed_package( 'plugin/fine.php', 'Fine', 'repo-fine', repository: 'owner/fine' ),
		);
		$inventory = new ProviderRepositoryInventoryPresenter( $this->providers(), $this->throwing_secrets(), $this->plugin_repository( $packages ), $this->theme_repository() );

		self::assertSame(
			array(
				array(
					'display_name' => 'New Install',
					'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fnew.php',
				),
				array(
					'display_name' => 'Elsewhere',
					'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Felsewhere.php',
				),
			),
			$inventory->identity_conflict_packages( 'gh', $packages[0] )
		);
		self::assertSame( array( 'Old Install' ), array_column( $inventory->identity_conflict_packages( 'gh', $packages[1] ), 'display_name' ) );
		self::assertSame( array(), $inventory->identity_conflict_packages( 'gh', $packages[3] ) );
	}

	public function test_repository_list_and_readiness_treat_case_spellings_of_one_id_as_one_ready_repository(): void {
		$projection = $this->repository_list_and_readiness(
			array(
				$this->managed_package( 'plugin/upper.php', 'Uppercase Locator', 'repo-shared', provider: 'bb', repository: 'Owner/Repo' ),
				$this->managed_package( 'plugin/lower.php', 'Lowercase Locator', 'repo-shared', provider: 'bb', repository: 'owner/repo' ),
			)
		);

		self::assertCount( 1, $projection['rows'] );
		self::assertFalse( $projection['rows'][0]['historical'] );
		self::assertNotSame( '', $projection['rows'][0]['detail_url'] );
		self::assertNotContains( 'Repository identity conflict', array_column( $projection['rows'][0]['statuses'], 'label' ) );
		self::assertCount( 1, $projection['readiness'] );
		self::assertSame( 'repo-shared', $projection['readiness'][0]['repository_id'] );
		self::assertSame( array(), $projection['readiness'][0]['reason_codes'] );
	}

	/** @return iterable<string, array{list<array{string, string, PackageSource}>}> */
	public static function conflicting_repository_spellings(): iterable {
		yield 'slashed and plain branch locators with different ids' => array( array( array( '/Owner/Repo/', 'repo-old', PackageSource::BRANCH ), array( 'owner/repo', 'repo-new', PackageSource::BRANCH ) ) );
		yield 'ids that differ only as numbers' => array( array( array( ' /Owner/Repo/ ', '01', PackageSource::BRANCH ), array( 'owner/repo', '1', PackageSource::BRANCH ) ) );
		yield 'ids with different whitespace' => array( array( array( '/Owner/Repo/', 'repo-id ', PackageSource::BRANCH ), array( 'owner/repo', 'repo-id', PackageSource::BRANCH ) ) );
		yield 'a published-release package with another id' => array( array( array( '/Owner/Repo/', 'repo-branch', PackageSource::BRANCH ), array( 'owner/repo', 'repo-release', PackageSource::RELEASE_ASSET ) ) );
	}

	/** @param list<array{string, string, PackageSource}> $spellings */
	#[DataProvider( 'conflicting_repository_spellings' )]
	public function test_repository_list_and_readiness_agree_on_each_conflict( array $spellings ): void {
		$packages = array();
		foreach ( $spellings as $index => list( $locator, $id, $source ) ) {
			$packages[] = $this->managed_package( 'plugin/conflict-' . $index . '.php', 'Conflict ' . $index, $id, $source, 'bb', repository: $locator );
		}
		$projection = $this->repository_list_and_readiness( $packages );

		self::assertCount( 2, $projection['rows'] );
		$expected_ids = array_column( $spellings, 1 );
		$row_ids      = array_column( $projection['rows'], 'repository_id' );
		sort( $expected_ids, SORT_STRING );
		sort( $row_ids, SORT_STRING );
		self::assertSame( $expected_ids, $row_ids );
		foreach ( $projection['rows'] as $row ) {
			self::assertTrue( $row['historical'] );
			self::assertSame( '', $row['detail_url'] );
			self::assertSame( array(), $row['actions'] );
			if ( 'branch' === $row['source_key'] ) {
				self::assertContains( 'Repository identity conflict', array_column( $row['statuses'], 'label' ) );
			}
		}
		self::assertCount( 1, $projection['readiness'] );
		self::assertNull( $projection['readiness'][0]['repository_id'] );
		self::assertSame( array( 'repository_identity_conflict' ), $projection['readiness'][0]['reason_codes'] );
	}

	public function test_signing_secret_usage_requires_a_locator_and_an_exact_authority_id(): void {
		$profiles = array();
		foreach ( array( '01', '1', '301', '301 ' ) as $index => $authority ) {
			$profile_id              = 'wh_' . str_repeat( (string) $index, 24 );
			$profiles[ $profile_id ] = self::webhook_profile( $profile_id, 'Secret ' . $index, 'repository', 'owner/saved', $authority );
		}
		$secrets = $this->secrets_with_webhooks( $profiles );

		$slash = $this->repository_list_and_readiness( array( $this->managed_package( 'plugin/slash.php', 'Slash', '301', provider: 'bb', repository: '///' ) ), $secrets );
		self::assertSame( array( 0, 0, 0, 0 ), array_column( $slash['webhook_rows'], 'usage_total' ) );
		self::assertSame( array( array(), array(), array(), array() ), array_column( $slash['webhook_rows'], 'push_repositories' ) );
		self::assertSame( WebhookReadiness::SECRET_NONE, $slash['readiness'][0]['local_secret_coverage'] );

		$packages = array();
		foreach ( array_values( $profiles ) as $index => $profile ) {
			$packages[] = $this->managed_package( 'plugin/pkg-' . $index . '.php', 'Package ' . $index, $profile['authority_id'], provider: 'bb', repository: 'owner/repo-' . $index );
		}
		$projection = $this->repository_list_and_readiness( $packages, $secrets );
		self::assertCount( 4, $projection['webhook_rows'] );
		foreach ( $projection['webhook_rows'] as $index => $row ) {
			self::assertSame( 1, $row['usage_total'] );
			self::assertSame( array( 'owner/repo-' . $index ), array_column( $row['usage']['repositories'], 'target' ) );
		}
	}

	public function test_signing_secret_lists_the_same_push_to_deploy_link_in_either_package_order(): void {
		$profile_id = 'wh_' . str_repeat( 'a', 24 );
		$secrets    = $this->secrets_with_webhooks( array( $profile_id => self::webhook_profile( $profile_id, 'Owner secret', 'owner', 'Owner' ) ) );
		$padded     = $this->managed_package( 'plugin/padded.php', 'Padded', '101', provider: 'bb', repository: ' /Owner/Repo/ ' );
		$plain      = $this->managed_package( 'plugin/plain.php', 'Plain', '101', provider: 'bb', repository: 'owner/repo' );
		$expected   = array(
			array(
				'repository' => 'owner/repo',
				'url'        => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
			),
		);

		foreach ( array( array( $padded, $plain ), array( $plain, $padded ) ) as $packages ) {
			$projection = $this->repository_list_and_readiness( $packages, $secrets );
			self::assertCount( 1, $projection['webhook_rows'] );
			self::assertSame( $expected, $projection['webhook_rows'][0]['push_repositories'] );
		}
	}

	private function example_package( PackageSource $source = PackageSource::BRANCH ): Package {
		return $this->managed_package( 'example/example.php', 'Example', 'repo-42', $source, repository: 'owner/example' );
	}

	/** @return array<string, string> */
	private static function confirm_result( string $outcome, ?string $repository = null, ?string $repository_id = null ): array {
		$result = array( 'outcome' => $outcome );
		if ( null !== $repository ) {
			$result['repository'] = $repository;
		}
		if ( null !== $repository_id ) {
			$result['repository_id'] = $repository_id;
		}
		return $result;
	}

	/** @return array<string, mixed> */
	private static function webhook_profile( string $id, string $label, string $scope, string $target, ?string $authority_id = null ): array {
		$profile = array(
			'id'         => $id,
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => 'file',
			'immutable'  => false,
			'configured' => true,
		);
		if ( null !== $authority_id ) {
			$profile['authority_id'] = $authority_id;
		}
		return $profile;
	}

	/** @param array<string, array<string, mixed>> $profiles */
	private function secrets_with_webhooks( array $profiles ): SecretsFile {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn( $profiles );
		return $secrets;
	}

	private function missing_secrets(): SecretsFile {
		return new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) );
	}

	/** @param array<int|string, Package> $deployment_plugins */
	private function plugin_repository( array $deployment_plugins, ?Package $selected_plugin = null ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $deployment_plugins );
		if ( null !== $selected_plugin ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $selected_plugin );
		}
		return $plugins;
	}

	/** @param list<Package> $deployment_themes */
	private function theme_repository( array $deployment_themes = array() ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( $deployment_themes );
		return $themes;
	}

	/**
	 * @param array<int|string, mixed> $query
	 * @return array<string, mixed>
	 */
	private function index_data( array $query, ?SecretsFile $secrets = null, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, bool $provider_credentials = false ): array {
		$_GET = $query;
		return $this->dashboard( $secrets ?? $this->missing_secrets(), plugins: $plugins, themes: $themes, provider_credentials: $provider_credentials )->get_index()['data'];
	}

	private function provider_settings_presenter( ProviderRegistry $providers, SecretsFile $secrets, PluginRepository $plugins, ThemeRepository $themes ): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), null, $plugins, $themes, null, new DashboardBranchCheckEvidenceStore(), new DashboardBranchCheckUpdaterLock() );
	}

	private function rendering_dashboard( SecretsFile $secrets ): Dashboard {
		$providers = $this->providers( true );
		$plugins   = $this->plugin_repository( array() );
		$themes    = $this->theme_repository();
		return new Dashboard( new Database(), $plugins, new Booster(), $themes, $this->provider_settings_presenter( $providers, $secrets, $plugins, $themes ), new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ), new AdminTabRegistry( $providers ), new ProviderDocumentationPresenter( $providers ), activity: $this->empty_activity_store() );
	}

	private function confirm_dashboard( DashboardRepositoryConfirmProvider $provider, Package $package, bool $has_conflict = false ): RoutingDashboard {
		$deployment_plugins = $has_conflict ? array( $package, $this->managed_package( 'example/conflict.php', 'Conflict', 'repo-conflict', repository: 'owner/example' ) ) : array( $package );
		return $this->dashboard( $this->throwing_secrets(), plugins: $this->plugin_repository( $deployment_plugins, $package ), providers: new ProviderRegistry( array( $provider ) ) );
	}

	/** @return array<string, string> */
	private function branch_check_query( Package $package, string $token ): array {
		return array(
			'package'                              => (string) $package->get_identifier(),
			'ran_booster_repository_branch_check'  => $token,
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);
	}

	private function xpath_of( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new DOMXPath( $document );
	}

	/** @param callable(): mixed $callback */
	private function capture_output( callable $callback ): string {
		ob_start();
		try {
			$callback();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** @param array<string, mixed> $ran_booster_view_data */
	private function render_view( string $ran_booster_view_path, array $ran_booster_view_data ): string {
		return $this->capture_output(
			static function () use ( $ran_booster_view_path, $ran_booster_view_data ): void {
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model as caller variables required by the production view.
				extract( $ran_booster_view_data, EXTR_SKIP );
				require dirname( __DIR__, 3 ) . '/views/' . $ran_booster_view_path;
			}
		);
	}

	/** @return array<int|string, mixed> */
	private function query_args_from_url( string $url, ?string $expected_fragment = null ): array {
		$parts = wp_parse_url( $url );
		self::assertIsArray( $parts );
		if ( null !== $expected_fragment ) {
			self::assertSame( $expected_fragment, $parts['fragment'] ?? null );
		}
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		return $query;
	}

	/**
	 * @param list<string> $present
	 * @param list<string> $absent
	 */
	private static function assert_html_fragments( string $html, array $present = array(), array $absent = array() ): void {
		foreach ( $present as $fragment ) {
			self::assertStringContainsString( $fragment, $html );
		}
		foreach ( $absent as $fragment ) {
			self::assertStringNotContainsString( $fragment, $html );
		}
	}

	/**
	 * @param list<Package> $packages
	 * @return array{rows:list<array<string,mixed>>,readiness:list<array<string,mixed>>,webhook_rows:list<array<string,mixed>>}
	 */
	private function repository_list_and_readiness( array $packages, ?SecretsFile $secrets = null ): array {
		$_GET = self::REPOSITORIES_QUERY;
		if ( null === $secrets ) {
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'assert_managed_storage_ready' )->willThrowException( new RuntimeException( 'Signing secrets are outside these repository-matching proofs.' ) );
		}
		$plugins   = $this->plugin_repository( $packages );
		$themes    = $this->theme_repository();
		$evaluator = new WebhookReadiness( $plugins, $themes, $secrets, new ReadyDashboardDatabase(), static fn (): bool => true );
		$data      = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, provider_credentials: true, webhook_assistance: $evaluator )->get_index()['data'];

		return array(
			'rows'         => array_values( $data['repository_table_rows'] ),
			'readiness'    => $evaluator->evaluate( 'bb' )['repositories'],
			'webhook_rows' => $data['webhook_list']['rows'],
		);
	}
}
