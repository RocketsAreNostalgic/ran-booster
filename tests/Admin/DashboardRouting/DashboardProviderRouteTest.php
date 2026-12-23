<?php
/**
 * Dashboard provider tab views, repository projections, readiness conflict resolution, check-now replays, and signing secrets tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Dashboard;
use RAN\Package;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use ReflectionMethod;
use RuntimeException;

final class DashboardProviderRouteTest extends DashboardIndexRoutingTestCase {

	public function test_provider_tab_builds_only_the_selected_provider_settings(): void {
		$_GET['tab'] = 'bb';

		$data = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ) )->get_index()['data'];

		self::assertSame( 'bb', $data['tab'] );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame( 'bb', $data['selected_provider'] );
		self::assertSame( 'Bitbucket', $data['provider']['label'] );
		self::assertSame(
			array( false, false, true, false, false, false ),
			array_column( $data['tabs'], 'active' )
		);
		self::assertArrayNotHasKey( 'onboarding', $data );
	}

	public function test_provider_route_selects_focused_views_tasks_and_bounded_list_state(): void {
		$_GET = array(
			'tab'             => 'bb',
			'view'            => 'signing-secrets',
			'panel'           => 'push-to-deploy',
			'repository_view' => 'releases',
			's'               => ' workspace ',
			'scope'           => 'owner',
			'status'          => 'ready',
			'orderby'         => 'usage',
			'order'           => 'desc',
		);

		$data = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ) )->get_index()['data'];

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

		$fallback = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ) )->get_index()['data'];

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

	/**
	 * @param array<string, mixed> $query
	 */
	#[DataProvider( 'unknown_route_requests' )]
	public function test_unknown_panel_or_view_is_a_closed_not_found_result( string $tab, array $query ): void {
		$_GET = array_merge( array( 'tab' => $tab ), $query );

		$data = $this->dashboard( $this->throwing_secrets(), provider_credentials: true )->get_index()['data'];

		self::assertTrue( $data['route_not_found'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
		foreach ( array( 'tab_view', 'troubleshooting_panel', 'troubleshooting', 'provider_view', 'provider_task', 'repository_view' ) as $key ) {
			self::assertArrayNotHasKey( $key, $data, $key );
		}

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model as caller variables required by the production index view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Page not found.</p></div>', $html );
		self::assertStringContainsString( 'class="notice notice-error inline ', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions><a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview">Back to Overview</a></div>', $html );
		self::assertStringNotContainsString( '<script', $html );
		self::assertStringNotContainsString( 'alert(1)', $html );
		self::assertStringNotContainsString( 'debug-capture', $html );
	}

	public function test_known_panels_and_views_are_not_reported_as_not_found(): void {
		foreach ( array(
			array( 'troubleshooting', array( 'panel' => 'logging' ) ),
			array( 'bb', array( 'view' => 'signing-secrets' ) ),
			array( 'bb', array( 'view' => 'credentials' ) ),
			array( 'bb', array( 'panel' => 'push-to-deploy' ) ),
			array(
				'bb',
				array(
					'panel'           => 'repositories',
					'repository_view' => 'releases',
				),
			),
		) as list( $tab, $query ) ) {
			$_GET = array_merge( array( 'tab' => $tab ), $query );
			$data = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ), provider_credentials: true )->get_index()['data'];
			self::assertArrayNotHasKey( 'route_not_found', $data, (string) wp_json_encode( $query ) );
		}
	}

	public function test_native_credential_failure_is_rendered_once_with_the_open_form(): void {
		$_GET                      = array(
			'tab'  => 'bb',
			'view' => 'credentials',
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['ran_booster']      = array(
			'action'   => 'save-access-profile',
			'provider' => 'bb',
			'id'       => '',
			'label'    => 'Draft label',
			'kind'     => 'api-key',
			'secret'   => 'NEVER-REDISPLAY',
		);
		$dashboard                 = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ), provider_credentials: true );
		$dashboard->messages       = array(
			array(
				'type'    => 'error',
				'code'    => 'ran_booster_credentials_error',
				'message' => 'Enter a label & try again.',
			),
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
		try {
			foreach ( array( 'native', 'missing', 'htmx', 'no-error' ) as $scenario ) {
				$_POST['ran_booster']['id'] = 'missing' === $scenario ? 'missing' : '';
				if ( 'htmx' === $scenario ) {
					$_SERVER['HTTP_HX_REQUEST'] = 'true';
				} else {
					unset( $_SERVER['HTTP_HX_REQUEST'] );
				}
				$messages = $dashboard->messages;
				if ( 'no-error' === $scenario ) {
					array_shift( $dashboard->messages );
				}
				$data = $dashboard->get_index()['data'];
				ob_start();
				try {
					( new ReflectionMethod( Dashboard::class, 'render' ) )->invoke( $dashboard, 'index', $data );
					$html = (string) ob_get_contents();
				} finally {
					ob_end_clean();
				}
				$dashboard->messages = $messages;
				$document            = new \DOMDocument();
				$previous            = libxml_use_internal_errors( true );
				$document->loadHTML( $html );
				libxml_clear_errors();
				libxml_use_internal_errors( $previous );
				$xpath = new \DOMXPath( $document );
				$error = '//*[@id="ran-booster-access-profile-error"]';
				self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form/*[1][@id="ran-booster-access-profile-error"])' ), $scenario );
				self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//*[@id="ran-booster-access-modal-title"]/../following-sibling::form/*[1][@id="ran-booster-access-profile-error"])' ), $scenario );
				self::assertSame( 'native' === $scenario ? 1.0 : 0.0, $xpath->evaluate( 'count(' . $error . '[not(@hidden)])' ), $scenario );
				self::assertSame( 'native' === $scenario ? 'Enter a label & try again.' : '', trim( (string) $xpath->evaluate( 'string(' . $error . ')' ) ), $scenario );
				self::assertSame( 'native' === $scenario ? 1.0 : 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form[@aria-describedby="ran-booster-access-profile-error"])' ), $scenario );
				self::assertSame( 'no-error' === $scenario ? 0.0 : 1.0, $xpath->evaluate( 'count(//p[text()="Enter a label & try again."])' ), $scenario );
				self::assertStringContainsString( 'Unrelated warning.', $html );
				self::assertStringContainsString( 'Unrelated success.', $html );
				self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(concat(" ", normalize-space(@class), " "), " notice-success ")]/descendant::p[text()="Unrelated success."])' ), $scenario );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-feedback-key="credential_test"])' ), $scenario );
				self::assertStringNotContainsString( 'NEVER-REDISPLAY', $html );
				if ( 'native' === $scenario ) {
					self::assertSame( 'Draft label', $xpath->evaluate( 'string(//input[@name="ran_booster[label]"]/@value)' ) );
					self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[secret]"]/@value)' ) );
				}
			}
		} finally {
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'] );
		}
	}

	public function test_provider_route_renders_the_prepared_accessible_filtered_and_paginated_outcome(): void {
		$_GET     = array(
			'tab'      => 'bb',
			'view'     => 'credentials',
			's'        => 'Credential',
			'kind'     => 'api-key',
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => '20',
		);
		$profiles = array();
		for ( $index = 1; $index <= 21; ++$index ) {
			$profiles[ 'profile-' . $index ] = array(
				'id'            => 'profile-' . $index,
				'label'         => sprintf( 'Credential %02d', $index ),
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'file',
				'configured'    => true,
			);
		}
		$profiles['filtered-canary'] = array(
			'id'            => 'filtered-canary',
			'label'         => 'Filtered canary',
			'kind'          => 'other',
			'configuration' => array(),
			'source'        => 'file',
			'configured'    => true,
		);
		$secrets                     = new class( $profiles ) extends SecretsFile {
			/** @param array<string, array<string,mixed>> $profiles */
			public function __construct( private array $profiles ) {
				parent::__construct( '/unused/test-secrets.php', array(), ShippedSecretPolicyCatalog::create() );
			}
			/** @return array<string, array<string, mixed>> */
			public function credential_profiles( ProviderCode|string $provider ): array {
				return 'bb' === (string) $provider ? $this->profiles : array();
			}
			public function webhook_profiles( ProviderCode|string $provider ): array {
				unset( $provider );
				return array();
			}
		};
		$dashboard                   = $this->dashboard( $secrets, provider_credentials: true );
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

		// Dashboard supplies a fixed provider-route model; the passive view only renders and escapes it.
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model as caller variables required by the production provider view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading"', $html );
		self::assertMatchesRegularExpression( '/<header[^>]*ran-booster-identity-header[^>]*>.*?ran-booster-identity-mark.*?<h2 id="ran-booster-provider-heading"[^>]*>Credentials<\/h2>/s', $html );
		self::assertStringContainsString( 'aria-labelledby="ran-booster-provider-heading"', $html );
		self::assertStringContainsString( '<th scope="col">', $html );
		self::assertStringContainsString( 'Page 1 of 2', $html );
		self::assertStringContainsString( '>Credential 01</strong>', $html );
		self::assertStringContainsString( '>Credential 20</strong>', $html );
		self::assertStringNotContainsString( '>Credential 21</strong>', $html );
		self::assertStringNotContainsString( 'Filtered canary', $html );
		self::assertStringContainsString( 'paged=2', $html );
		self::assertStringNotContainsString( 'profile-21', $html );
		self::assertStringContainsString( 'data-ran-booster-card="provider"', $html );

		// Provider list views use the outer section as a Card host.
		foreach ( array( array( 'gh', 'credentials', true ), array( 'bb', 'credentials', true ), array( 'gh', 'signing-secrets', true ), array( 'bb', 'signing-secrets', true ), array( 'gh', 'overview', false ), array( 'other', 'credentials', true ) ) as list( $code, $view, $expected ) ) {
			$provider['code'] = $code;
			$provider_view    = $view;
			ob_start();
			require dirname( __DIR__, 3 ) . '/views/provider.php';
			$rendered = (string) ob_get_clean();
			self::assertSame( $expected ? 1 : 0, preg_match( '/<section class="ran-booster-page-shell ran-booster-provider[^>]*data-ran-booster-card="provider"/', $rendered ) );
			if ( in_array( $view, array( 'credentials', 'signing-secrets' ), true ) ) {
				if ( 1 !== preg_match( '/<div class="ran-booster-collection">\s*<div class="ran-booster-collection__toolbar">\s*<form class="ran-booster-provider-list-controls" method="get"[\s\S]*?<\/form>\s*<\/div>\s*<div class="ran-booster-data-table-wrap" role="region" tabindex="0" aria-label="[^"]+">\s*<table [\s\S]*?<\/table>\s*<\/div>\s*<div class="ran-booster-provider-table-navigation">/', $rendered ) ) {
					self::fail( 'The ' . $view . ' filters, table and pagination must share one collection frame.' );
				}
			}
			if ( 'credentials' === $view ) {
				self::assertStringContainsString( '<form class="ran-booster-provider-list-controls" method="get"', $rendered );
				self::assertStringContainsString( '<th scope="col">', $rendered );
				self::assertStringContainsString( 'Page 1 of 2', $rendered );
			}
		}

		$_GET['replace_credential'] = 'profile-21';
		$replacement_data           = $this->dashboard( $secrets, provider_credentials: true )->get_index()['data'];
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model to its production view.
		extract( $replacement_data );
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/provider.php';
		$replacement_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Page 2 of 2', $replacement_html );
		self::assertStringContainsString( '>Credential 21</strong>', $replacement_html );
		self::assertStringContainsString( 'data-id="profile-21"', $replacement_html );

		$_GET['replace_credential'] = 'unknown-profile';
		$unknown_data               = $this->dashboard( $secrets, provider_credentials: true )->get_index()['data'];
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model to its production view.
		extract( $unknown_data );
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/provider.php';
		$unknown_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Page 1 of 2', $unknown_html );
		self::assertStringNotContainsString( 'data-id="unknown-profile"', $unknown_html );
	}

	public function test_provider_route_renders_anormalized_repository_selection(): void {
		$_GET    = array(
			'tab'        => 'bb',
			'panel'      => 'repositories',
			'repository' => 'repo-route',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/route.php'     => $this->managed_package(
					'plugin/route.php',
					'Route Plugin',
					'repo-route',
					\RAN\PackageSource::RELEASE_ASSET,
					'bb',
					repository: 'workspace/route'
				),
				'plugin/automatic.php' => $this->managed_package(
					'plugin/automatic.php',
					'Automatic Plugin',
					'repo-automatic',
					provider: 'bb',
					policy: \RAN\Deployment\DeploymentPolicy::AUTOMATIC,
					repository: 'workspace/automatic'
				),
			)
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		self::assertSame( 'repo-route', $data['requested_repository_id'] );
		self::assertSame( 'repo-route', $data['selected_repository_row']['repository_id'] );
		self::assertSame( 'attention', $data['webhook_summary']['tone'] );
		self::assertStringContainsString( 'Automatic branch deployments require a webhook secret', $data['webhook_summary']['description'] );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed route model is rendered through the production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Integration status', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-view=', $html );
		self::assertStringNotContainsString( 'Back to repositories', $html );
		self::assertStringContainsString( 'Packages (1)', $html );
		self::assertStringContainsString( 'Push-to-Deploy', $html );
		self::assertStringContainsString( 'ran-booster-repository-detail__layout', $html );
		self::assertStringContainsString( 'ran-booster-repository-detail__sidebar', $html );
		self::assertStringContainsString( 'Repository summary', $html );
		self::assertStringNotContainsString( 'Management history', $html );
		self::assertStringContainsString( 'workspace/route', $html );
		self::assertStringNotContainsString( 'data-ran-booster-provider-repository-filter', $html );
		self::assertStringNotContainsString( 'Repository access', $html );
		self::assertStringNotContainsString( 'Public repository lookup', $html );
		self::assertStringNotContainsString( 'data-ran-booster-provider-task="status"', $html );
		self::assertStringNotContainsString( 'ran-booster-provider__footer', $html );
	}

	/** @return iterable<string, array{string}> */
	public static function release_repository_route_ids(): iterable {
		yield 'trailing whitespace' => array( 'repo-id ' );
		yield 'query delimiters and surrounding whitespace' => array( ' repo&+=#%/ ' );
	}

	#[DataProvider( 'release_repository_route_ids' )]
	public function test_release_repository_manage_link_preserves_the_provider_id( string $repository_id ): void {
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'plugin/route.php', 'Route Plugin', $repository_id, \RAN\PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/route' ),
			)
		);
		$dashboard = $this->dashboard( $this->createStub( SecretsFile::class ), plugins: $plugins, provider_credentials: true );
		$list      = $dashboard->get_index()['data'];
		self::assertCount( 1, $list['repository_table_rows'] );
		$row = $list['repository_table_rows'][0];
		self::assertSame( 'release_asset', $row['source_key'] );
		self::assertNotSame( '', $row['detail_url'] );

		// Follow the generated link through the same query decoding as a GET request.
		$parts = wp_parse_url( $row['detail_url'] );
		self::assertIsArray( $parts );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		self::assertSame( $repository_id, $query['repository'] ?? null );

		$_GET   = $query;
		$detail = $dashboard->get_index()['data'];
		self::assertSame( $repository_id, $detail['requested_repository_id'] );
		self::assertSame( $repository_id, $detail['selected_repository_row']['repository_id'] ?? null );
		self::assertSame( 'workspace/route', $detail['selected_repository_row']['repository'] ?? null );

		foreach ( array( $detail['provider_return_url'] ) as $url ) {
			$parts = wp_parse_url( $url );
			self::assertIsArray( $parts );
			$query = array();
			wp_parse_str( $parts['query'] ?? '', $query );
			self::assertSame( $repository_id, $query['repository'] ?? null );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function opaque_repository_link_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[DataProvider( 'opaque_repository_link_ids' )]
	public function test_package_push_link_selects_the_exact_repository_id( string $repository_id ): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'plugin/exact.php', 'Exact', $repository_id, provider: 'bb', repository: 'workspace/exact' ),
				$this->managed_package( 'plugin/other.php', 'Other', 'repo-id', provider: 'bb', repository: 'workspace/other' ),
			)
		);
		$url = \RAN\Admin\PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'bb', $repository_id );
		self::assertIsString( $url );
		$parts = wp_parse_url( $url );
		self::assertIsArray( $parts );
		self::assertSame( 'ran-booster-repository-webhook-heading', $parts['fragment'] ?? null );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		self::assertArrayNotHasKey( 'repository_view', $query );
		$_GET = $query;

		$data = $this->dashboard( $this->createStub( SecretsFile::class ), plugins: $plugins, provider_credentials: true )->get_index()['data'];
		self::assertSame( $repository_id, $data['selected_repository_row']['repository_id'] ?? null );
		self::assertSame( 'workspace/exact', $data['selected_repository_row']['repository'] ?? null );
		self::assertArrayNotHasKey( 'route_not_found', $data );
	}

	public function test_repository_detail_does_not_invoke_removed_release_sections_hook(): void {
		$_GET    = array(
			'tab'             => 'bb',
			'panel'           => 'repositories',
			'repository'      => 'repo-route',
			'repository_view' => 'releases',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/route.php' => $this->managed_package(
					'plugin/route.php',
					'Route Plugin',
					'repo-route',
					\RAN\PackageSource::RELEASE_ASSET,
					'bb',
					repository: 'workspace/route'
				),
			)
		);
		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		$release_hook_called = false;
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_repository_release_sections'][] = static function () use ( &$release_hook_called ): void {
			$release_hook_called = true;
		};
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed route model is rendered through the production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertArrayNotHasKey( 'route_not_found', $data );
		self::assertArrayNotHasKey( 'repository_view', $data );
		self::assertFalse( $release_hook_called );
		self::assertStringContainsString( 'Packages (1)', $html );
		self::assertStringContainsString( 'Push-to-Deploy', $html );
	}

	public function test_provider_repository_projection_unifies_package_types_and_sources_by_stable_identity(): void {
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package(
					'plugin/shared.php',
					'Shared Plugin',
					'repo-shared',
					provider: 'bb',
					repository: 'workspace/shared',
					subdirectory: 'packages/plugin'
				),
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				$this->managed_package(
					'shared-theme',
					'Shared Theme',
					'repo-shared',
					\RAN\PackageSource::RELEASE_ASSET,
					'bb',
					repository: 'workspace/shared'
				),
			)
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ),
			plugins: $plugins,
			themes: $themes,
			provider_credentials: true
		)->get_index()['data'];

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
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array( $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repo-example', provider: 'bb' ) )
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$data['provider_repositories']['repositories'][0]['package_summaries'][0]['settings_url']
		);
	}

	public function test_provider_repository_projection_keeps_webhook_settings_url_when_release_precedes_branch(): void {
		$_GET             = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$release_packages = array();
		for ( $index = 1; $index <= 20; ++$index ) {
			$release_packages[] = $this->managed_package(
				'release-shared-' . $index . '.php',
				'Release Shared ' . $index,
				'repo-shared',
				\RAN\PackageSource::RELEASE_ASSET,
				'bb',
				repository: 'workspace/shared'
			);
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $release_packages );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				$this->managed_package(
					'branch-shared',
					'Branch Shared',
					'repo-shared',
					policy: \RAN\Deployment\DeploymentPolicy::AUTOMATIC,
					provider: 'bb',
					repository: 'workspace/shared'
				),
			)
		);

		$data       = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ),
			plugins: $plugins,
			themes: $themes,
			provider_credentials: true
		)->get_index()['data'];
		$repository = $data['provider_repositories']['repositories'][0];

		self::assertSame( 'mixed', $repository['source'] );
		self::assertSame( 'https://example.test/workspace/shared/settings/hooks', $repository['webhook_settings_url'] );
		self::assertTrue( $repository['has_automatic_branch_consumer'] );
		self::assertCount( 20, $repository['package_summaries'] );
		self::assertSame( 1, $repository['package_summaries_omitted'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $data );
	}

	public function test_provider_repository_projection_fails_closed_for_conflicting_stable_identity(): void {
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'plugin/one.php', 'One', 'repo-conflict', provider: 'bb', repository: 'workspace/one' ),
				$this->managed_package( 'plugin/two.php', 'Two', 'repo-conflict', provider: 'bb', repository: 'workspace/two' ),
				$this->managed_package( 'plugin/three.php', 'Three', 'repo-three', provider: 'bb', repository: 'workspace/shared-locator' ),
				$this->managed_package( 'plugin/four.php', 'Four', 'repo-four', provider: 'bb', repository: 'workspace/shared-locator' ),
			)
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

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

		ob_start();
		( new \RAN\Admin\Component\RepositoryTableRenderer() )->render( 'heading', array_values( $data['repository_table_rows'] ) );
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '#<li><a href="[^"]+package=plugin%2Ftwo\.php">Two</a></li>#', $html );
		self::assertStringContainsString( 'id="' . \RAN\Admin\Component\RepositoryTableRenderer::anchor( 'repo-three' ) . '"', $html );
		self::assertStringNotContainsString( 'Manage repository', $html );
	}

	public function test_combined_check_now_runs_conditional_confirm_and_replays_from_transient(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example' );
		$check   = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$confirm = new \ReflectionProperty( Dashboard::class, 'repository_branch_check_confirm' );
		$nonce   = \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) );

		// Healthy package with no conflict runs only the branch check and makes zero identity lookup requests.
		$healthy_provider = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-42' );
		$healthy_dash     = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $healthy_provider ) ) );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '0000000000000001',
			'_ran_booster_repository_branch_nonce' => $nonce,
		);
		self::assertSame( 'verified', $check->invoke( $healthy_dash, $package, 'plugin', false ) );
		self::assertNull( $confirm->getValue( $healthy_dash ) );
		self::assertSame( 1, $healthy_provider->prepare_calls );
		self::assertSame( 0, $healthy_provider->resolve_calls );

		// When identity conflict exists or branch check reports repository_changed, Check now runs confirm and replays from cache.
		$token_index = 2;
		foreach ( array(
			'current'           => array( new DashboardRepositoryConfirmProvider( 'Owner/Example', 'repo-42' ), true, 'verified', array( 'outcome' => 'current' ) ),
			'renamed same ID'   => array(
				new DashboardRepositoryConfirmProvider( 'owner/renamed', 'repo-42' ),
				true,
				'verified',
				array(
					'outcome'    => 'renamed',
					'repository' => 'owner/renamed',
				),
			),
			'recreated repo'    => array(
				new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', 'repository_identity_changed' ),
				false,
				'repository_changed',
				array(
					'outcome'       => 'different',
					'repository'    => 'owner/example',
					'repository_id' => 'repo-99',
				),
			),
			'padded ID differs' => array(
				new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-42 ', 'repository_identity_changed' ),
				false,
				'repository_changed',
				array(
					'outcome'       => 'different',
					'repository'    => 'owner/example',
					'repository_id' => 'repo-42 ',
				),
			),
			'lookup failure'    => array(
				new DashboardRepositoryConfirmProvider( null, null, 'repository_identity_changed' ),
				false,
				'repository_changed',
				array( 'outcome' => 'unavailable' ),
			),
		) as $case => list( $provider, $has_conflict, $expected_branch, $expected_confirm ) ) {
			$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
			$_GET      = array(
				'ran_booster_repository_branch_check'  => sprintf( '%016x', $token_index++ ),
				'_ran_booster_repository_branch_nonce' => $nonce,
			);

			self::assertSame( $expected_branch, $check->invoke( $dashboard, $package, 'plugin', $has_conflict ), $case );
			self::assertSame( $expected_confirm, $confirm->getValue( $dashboard ), $case );
			self::assertSame( 1, $provider->resolve_calls, $case );
			self::assertSame( 'owner/example', $provider->request?->locator, $case );

			// Reloading the exact same token replays both branch outcome and confirm result without repeating remote calls.
			self::assertSame( $expected_branch, $check->invoke( $dashboard, $package, 'plugin', $has_conflict ), $case . ' replay' );
			self::assertSame( $expected_confirm, $confirm->getValue( $dashboard ), $case . ' replay confirm' );
			self::assertSame( 1, $provider->prepare_calls, $case . ' replay prepare' );
			self::assertSame( 1, $provider->resolve_calls, $case . ' replay resolve' );
		}

		// Auth, rate-limit, unreachable, and 404 failures skip identity lookup even when a conflict exists.
		foreach ( array(
			'auth rejected' => 'credential_rejected',
			'rate limited'  => 'rate_limited',
			'unreachable'   => 'http_5xx',
			'not found 404' => 'repository_not_found_or_no_access',
		) as $case => $failure_code ) {
			$provider  = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', $failure_code );
			$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
			$_GET      = array(
				'ran_booster_repository_branch_check'  => sprintf( '%016x', $token_index++ ),
				'_ran_booster_repository_branch_nonce' => $nonce,
			);

			$check->invoke( $dashboard, $package, 'plugin', true );
			self::assertNull( $confirm->getValue( $dashboard ), $case );
			self::assertSame( 0, $provider->resolve_calls, $case );
		}
	}

	public function test_check_now_gates_args_on_manage_options_and_releases_identity_check_uses_signed_get_landing_and_replay_cache(): void {
		$provider  = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99' );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$branch    = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example' );
		$release   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', \RAN\PackageSource::RELEASE_ASSET, repository: 'owner/example' );
		$identity  = new ReflectionMethod( Dashboard::class, 'requested_package_release_identity_check' );

		// Without manage_options the package page offers no Check now args and no removed confirm args.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $branch );
		$_GET   = array( 'package' => 'example/example.php' );
		$result = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, providers: new ProviderRegistry( array( $provider ) ) )->get_plugins();
		self::assertSame( 'packages/edit', $result['view'] );
		self::assertArrayNotHasKey( 'repository_confirm_args', $result['data'] );
		self::assertNull( $result['data']['repository_branch_check_args'] );

		// Releases GET landing requires manage_options, RELEASE_ASSET source, valid signed nonce, and skips healthy packages.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$identity_action = \RAN\Admin\ReleaseManagement\ReleaseManagementControls::release_identity_check_nonce_action( 'plugin', 'example/example.php', 1, 'aaaaaaaaaaaaaaaa' );
		$_GET            = array(
			'ran_booster_release_identity_check'  => 'aaaaaaaaaaaaaaaa',
			'_ran_booster_release_identity_nonce' => \RAN\wp_create_nonce( $identity_action ),
		);
		self::assertNull( $identity->invoke( $dashboard, $release, 'plugin', false ), 'Healthy Releases package makes zero identity lookup requests.' );
		self::assertNull( $identity->invoke( $dashboard, $branch, 'plugin', true ), 'Branch package ignores release identity check args.' );
		self::assertSame( 0, $provider->resolve_calls );

		// Releases with repository_identity_conflict runs lookup once and replays from the 1-hour cache.
		$expected_different = array(
			'outcome'       => 'different',
			'repository'    => 'owner/example',
			'repository_id' => 'repo-99',
		);
		self::assertSame( $expected_different, $identity->invoke( $dashboard, $release, 'plugin', true ) );
		self::assertThat( $identity->invoke( $dashboard, $release, 'plugin', true ), self::identicalTo( $expected_different ), 'Reload replays from cache.' );
		self::assertSame( 1, $provider->resolve_calls );

		// Without manage_options, Releases GET landing never runs lookup.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assertNull( $identity->invoke( $dashboard, $release, 'plugin', true ) );
		self::assertSame( 1, $provider->resolve_calls );
	}

	public function test_superseded_branch_check_replay_discards_cached_different_confirm_and_does_not_disable_actions(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$evidence = new DashboardBranchCheckEvidenceStore();
		$provider = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', 'repository_identity_changed' );
		$nonce    = \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) );

		// First request runs Check now -> repository_changed + confirm=different cached in the 1-hour replay transient.
		$release_controls = \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture::controls(
			new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble(
				\RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture::status( 'branch', revision: $package->get_source_revision() )
			)
		);
		$dashboard        = $this->dashboard(
			new SecretsFile( null, array(), ShippedSecretPolicyCatalog::create(), new \RAN\Tests\Secrets\InMemorySiteKeyStore( 'provider-route-unconfigured' ) ),
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence,
			release_management: $release_controls
		);
		$_GET             = array(
			'page'                                 => 'ran-booster-plugins',
			'package'                              => 'example/example.php',
			'ran_booster_repository_branch_check'  => '000000000000abcd',
			'_ran_booster_repository_branch_nonce' => $nonce,
		);
		$initial          = $dashboard->get_plugins();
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

		// Render the edit view and Releases tab and verify neither the obsolete warning nor disabled Reinstall / Use releases appears.
		ob_start();
		( static function ( array $ran_booster_view_data ): void {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Mirrors Dashboard::render() template extraction in test.
			extract( $ran_booster_view_data, EXTR_SKIP );
			require dirname( __DIR__, 3 ) . '/views/packages/edit.php';
		} )( $replayed['data'] );
		$html = (string) ob_get_clean();

		ob_start();
		$release_controls->render_advanced_source_section(
			'edit',
			'plugin',
			'release_asset',
			new \RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection( 'branch', 'plugin', $package->get_source_revision() ),
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php'
		);
		$releases_tab_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'id="ran-booster-repository-confirm-result"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-changed="1"', $html );
		self::assertStringContainsString( 'data-update-can-run="1"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-changed="1"', $releases_tab_html );
		self::assertStringContainsString( 'data-ran-booster-use-releases-ready="true"', $releases_tab_html );
	}

	public function test_branch_readiness_names_the_packages_that_disagree_about_the_repository(): void {
		$packages = array(
			$this->managed_package( 'plugin/old.php', 'Old Install', 'repo-old', repository: 'owner/repo' ),
			$this->managed_package( 'plugin/new.php', 'New Install', 'repo-new', repository: '/Owner/Repo/' ),
			$this->managed_package( 'plugin/elsewhere.php', 'Elsewhere', 'repo-old', \RAN\PackageSource::RELEASE_ASSET, repository: 'owner/moved' ),
			$this->managed_package( 'plugin/fine.php', 'Fine', 'repo-fine', repository: 'owner/fine' ),
		);
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$inventory = new \RAN\Admin\ProviderRepositoryInventoryPresenter( $this->providers(), $this->throwing_secrets(), $plugins, $themes );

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

	/** @return iterable<string,array{list<array{string,string,\RAN\PackageSource}>}> */
	public static function conflicting_repository_spellings(): iterable {
		yield 'slashed and plain branch locators with different ids' => array(
			array(
				array( '/Owner/Repo/', 'repo-old', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', 'repo-new', \RAN\PackageSource::BRANCH ),
			),
		);
		yield 'ids that differ only as numbers' => array(
			array(
				array( ' /Owner/Repo/ ', '01', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', '1', \RAN\PackageSource::BRANCH ),
			),
		);
		yield 'ids with different whitespace' => array(
			array(
				array( '/Owner/Repo/', 'repo-id ', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', 'repo-id', \RAN\PackageSource::BRANCH ),
			),
		);
		yield 'a published-release package with another id' => array(
			array(
				array( '/Owner/Repo/', 'repo-branch', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', 'repo-release', \RAN\PackageSource::RELEASE_ASSET ),
			),
		);
	}

	/** @param list<array{string,string,\RAN\PackageSource}> $spellings */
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
		$secrets  = $this->createStub( SecretsFile::class );
		$profiles = array();
		foreach ( array( '01', '1', '301', '301 ' ) as $index => $authority ) {
			$profile_id              = 'wh_' . str_repeat( (string) $index, 24 );
			$profiles[ $profile_id ] = array(
				'id'           => $profile_id,
				'label'        => 'Secret ' . $index,
				'scope'        => 'repository',
				'target'       => 'owner/saved',
				'authority_id' => $authority,
				'source'       => 'file',
				'configured'   => true,
			);
		}
		$secrets->method( 'webhook_profiles' )->willReturn( $profiles );
		$slash = $this->repository_list_and_readiness(
			array( $this->managed_package( 'plugin/slash.php', 'Slash', '301', provider: 'bb', repository: '///' ) ),
			$secrets
		);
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
		$secrets    = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn(
			array(
				$profile_id => array(
					'id'         => $profile_id,
					'label'      => 'Owner secret',
					'scope'      => 'owner',
					'target'     => 'Owner',
					'source'     => 'file',
					'immutable'  => false,
					'configured' => true,
				),
			)
		);
		$padded   = $this->managed_package( 'plugin/padded.php', 'Padded', '101', provider: 'bb', repository: ' /Owner/Repo/ ' );
		$plain    = $this->managed_package( 'plugin/plain.php', 'Plain', '101', provider: 'bb', repository: 'owner/repo' );
		$expected = array(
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

	/**
	 * @param list<Package> $packages
	 * @return array{rows:list<array<string,mixed>>,readiness:list<array<string,mixed>>,webhook_rows:list<array<string,mixed>>}
	 */
	private function repository_list_and_readiness( array $packages, ?SecretsFile $secrets = null ): array {
		$_GET      = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$secrets ??= new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array(), ShippedSecretPolicyCatalog::create() );
			}

			public function assert_managed_storage_ready(): void {
				throw new RuntimeException( 'Signing secrets are outside these repository-matching proofs.' );
			}
		};
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$evaluator = new WebhookReadiness( $plugins, $themes, $secrets, new ReadyDashboardDatabase(), static fn (): bool => true );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$data = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, provider_credentials: true, webhook_assistance: $evaluator )->get_index()['data'];

		return array(
			'rows'         => array_values( $data['repository_table_rows'] ),
			'readiness'    => $evaluator->evaluate( 'bb' )['repositories'],
			'webhook_rows' => $data['webhook_list']['rows'],
		);
	}
}
