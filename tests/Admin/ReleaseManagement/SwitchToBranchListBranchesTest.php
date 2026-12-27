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
	 * @param (callable(string, string): ?array{provider: string, credential_id: ?string})|null            $package_credential_context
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
			static fn ( string $type, array $repository, string $channel ) => $prospective->read_candidates( $type, $repository, 'prerelease' === $channel ? 'prerelease' : 'stable' ),
			null,
			null,
			null,
			array( $tracking, 'last_check' ),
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

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_switch_to_branch_links_general_credentials_tab_when_public_repo_has_both_assigned_and_distinct_default_lookup_credential(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_repository_admin_nonce_result'] = 1;
		$GLOBALS['ran_booster_test_capabilities']             = array(
			'manage_options'   => true,
			'activate_plugins' => true,
			'update_plugins'   => true,
		);
		$host_db = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated bootstrap test supplies WordPress's global database prefix and unlocked auto_updater.lock reads.
		$GLOBALS['wpdb'] = new class( $host_db ) extends \wpdb {
			public string $prefix      = 'wp_';
			public string $base_prefix = 'wp_';
			public string $options     = 'wp_options';
			public string $last_error  = '';
			public string $basename;

			public function __construct( private \RAN\Tests\RepositoryProvider\HostSelectionDatabase $inner ) {
				$this->basename = $inner->basename;
			}

			/**
			 * @param string $query
			 * @return int|bool
			 */
			public function query( $query ) {
				return $this->inner->query( $query );
			}

			public function get_charset_collate(): string {
				return $this->inner->get_charset_collate();
			}

			/** @param string $value */
			public function esc_like( $value ): string {
				return $this->inner->esc_like( $value );
			}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				$query = (string) $query;
				if ( str_contains( $query, 'active_plugins' ) || in_array( 'active_plugins', $args, true ) ) {
					return $this->inner->prepare( $query, ...$args );
				}
				return $query;
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): ?string {
				if ( str_contains( (string) $query, 'active_plugins' ) ) {
					return $this->inner->get_var( $query, $x, $y );
				}
				return null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
				if ( str_contains( (string) $query, 'active_plugins' ) ) {
					return $this->inner->get_row( $query, $output, $y );
				}
				return null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				if ( str_contains( (string) $query, 'active_plugins' ) ) {
					return $this->inner->get_results( $query, $output );
				}
				return array();
			}
		};

		$run_case = function ( bool $is_private, string $assigned_credential_id, ?string $default_lookup_credential_id ): array {
			$container = new \RAN\Internal\CoreContainer();
			$booster   = new \RAN\Booster( $container );
			$database  = $this->createStub( \RAN\Storage\Database::class );
			$database->method( 'is_ready' )->willReturn( true );

			$package = \RAN\Plugin::from_wp_array(
				'example/example.php',
				array(
					'Name'        => 'Example',
					'PluginURI'   => 'https://example.test/',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => 'Example',
					'AuthorURI'   => 'https://example.test/',
					'TextDomain'  => 'example',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Example',
					'AuthorName'  => 'Example',
				)
			);
			$package->set_repository(
				new \RAN\ManagedRepository(
					'gh',
					'owner/repo',
					'repo-42',
					'main',
					$is_private,
					'' !== $assigned_credential_id ? $assigned_credential_id : null
				)
			);
			$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 4 );
			$package->set_adoption_token( \RAN\AdoptionIdentity::create( 'gh', 'repo-42' ) );

			$plugins = $this->createStub( \RAN\Storage\PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

			$lookup_store = new class( $default_lookup_credential_id ) extends \RAN\Settings\PublicRepositoryLookupProfileStore {
				public function __construct( private ?string $profile_id ) {
				}

				public function get( string $provider_code ): ?string {
					return 'gh' === $provider_code ? $this->profile_id : null;
				}
			};

			$provider = new class() implements \RAN\RepositoryProvider\RepositoryProvider {
				use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

				public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
					return new \RAN\RepositoryProvider\ProviderMetadata(
						\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
						'GitHub',
						'https://github.com/',
						'Owner',
						archive_api_version: 2
					);
				}

				public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
					unset( $request );
					throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'credential_rejected', 401 ) );
				}

				public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
					unset( $request );
					throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'credential_rejected', 401 ) );
				}

				public function cleanup_archive( \RAN\RepositoryProvider\PreparedArchive $archive ): void {
					unset( $archive );
				}
			};

			$secrets_path = sys_get_temp_dir() . '/ran-booster-switch-cred-' . bin2hex( random_bytes( 8 ) ) . '.php';
			try {
				( new \RAN\BoosterServiceProvider() )->register(
					$container,
					$booster,
					( require dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ),
					$GLOBALS['wpdb']->basename
				);
				$container->bind(
					\RAN\Secrets\SecretsFile::class,
					new \RAN\Secrets\SecretsFile(
						$secrets_path,
						array(),
						\RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create(),
						new \RAN\Tests\Secrets\InMemorySiteKeyStore( $secrets_path )
					)
				);
				$container->bind( \RAN\Booster::class, $booster );
				$container->bind( \RAN\Storage\Database::class, $database );
				$container->bind( \RAN\Deployment\DeploymentAttemptRepository::class, new \RAN\Deployment\DeploymentAttemptRepository( $GLOBALS['wpdb'], database_lifecycle: $database ) );
				$container->bind( \RAN\Storage\PluginRepository::class, $plugins );
				$container->bind( \RAN\Settings\PublicRepositoryLookupProfileStore::class, $lookup_store );
				$registry = \RAN\Tests\Admin\Support\GitHubSupplierState::apply(
					new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) ),
					\RAN\RepositoryProvider\ProviderRegistry::GITHUB_BUNDLED
				);
				$registry->seal();
				$container->bind( \RAN\RepositoryProvider\ProviderRegistry::class, $registry );

				$controls = $container->make( ReleaseManagementControls::class );
				$nonce    = \RAN\Admin\ReleaseManagement\wp_create_nonce( $container->make( \RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade::class )->nonce_action( 'return_preflight', 'plugin', 'example/example.php', 4 ) );
				$preview  = $controls->process_return_preflight_request(
					array(
						'expected_type'            => 'plugin',
						'expected_identifier'      => 'example/example.php',
						'expected_source_revision' => '4',
						'target_branch'            => 'main',
						'_wpnonce'                 => $nonce,
					)
				);

				return $preview;
			} finally {
				if ( is_file( $secrets_path ) ) {
					unlink( $secrets_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temp file cleanup.
				}
			}
		};

		// Public repo with BOTH an assigned credential AND a distinct provider default lookup credential:
		// identity is uncertain, so link to the general Credentials tab without guessing replace_credential=.
		$ambiguous = $run_case( false, 'cred-assigned', 'cred-default-lookup' );
		self::assertFalse( $ambiguous['successful'] );
		self::assertSame( 'provider_credential_rejected', $ambiguous['code'] );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			$ambiguous['data']['credential_link']['url'] ?? null
		);
		self::assertStringNotContainsString( 'replace_credential=', (string) ( $ambiguous['data']['credential_link']['url'] ?? '' ) );

		// Single unambiguous candidate cases still target &replace_credential=<id>.
		$private_assigned = $run_case( true, 'cred-assigned', 'cred-default-lookup' );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-assigned',
			$private_assigned['data']['credential_link']['url'] ?? null
		);

		$public_assigned_only = $run_case( false, 'cred-assigned', null );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-assigned',
			$public_assigned_only['data']['credential_link']['url'] ?? null
		);

		$public_lookup_only = $run_case( false, '', 'cred-default-lookup' );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-default-lookup',
			$public_lookup_only['data']['credential_link']['url'] ?? null
		);

		$public_same_id = $run_case( false, 'cred-shared', 'cred-shared' );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-shared',
			$public_same_id['data']['credential_link']['url'] ?? null
		);
	}
}
