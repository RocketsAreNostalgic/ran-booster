<?php
/**
 * Switch-to-branch branch listing, filtering, encoding, and credential-link authority tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\{AdoptionIdentity, Booster, BoosterServiceProvider, ManagedRepository, PackageSource, Plugin};
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderRequestFailed, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider};
use RAN\Secrets\SecretsFile;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\{Database, PluginRepository};
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\HostSelectionDatabase;
use RAN\Tests\RepositoryProvider\Support\{ShippedSecretPolicyCatalog, SuppliesProviderDiagnostics};
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\{AssertsMarkupStrings, InMemoryPublicRepositoryLookupProfileStore};
use wpdb;

/** Verifies Switch to branch branch-listing capability gating, no-JS round-trips, and credential link authority. */
final class SwitchToBranchListBranchesTest extends TestCase {
	use AssertsMarkupStrings;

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
	 * @param (callable(string): bool)|null                                                                       $available
	 * @param (callable(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null $lister
	 * @param (callable(string, string): ?array{provider: string, credential_id: ?string})|null                   $package_credential_context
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
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$html     = self::render_release_section( $this->make_controls( $tracking, static fn (): bool => false ) );

		self::assertStringContainsString( 'data-ran-booster-return-lookup', $html );
		self::assert_omits_all( $html, array( 'data-ran-booster-return-branch-list', 'data-ran-booster-return-branch-picker-panel' ) );
	}

	public function test_switch_to_branch_shows_list_branches_when_provider_supports_capability(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$html     = self::render_release_section(
			$this->make_controls( $tracking, static fn ( string $provider ): bool => 'gh' === $provider )
		);

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-return-lookup',
				'data-ran-booster-return-branch-list',
				'data-ran-booster-return-list-action="ran_booster_branch_return_list"',
				'data-ran-booster-return-branch-picker-panel',
			)
		);
	}

	public function test_ajax_return_branch_list_returns_bounded_branches_and_handles_rate_limit(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$request  = self::return_request( $tracking, 'return_preflight' );

		$result = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			self::branch_lister( array( 'main', 'develop' ) )
		)->process_return_branch_list_request( $request );

		self::assertTrue( $result['successful'] );
		self::assertSame( 'ready', $result['code'] );
		self::assertSame( array( 'main', 'develop' ), $result['data']['branches'] );
		self::assertSame( 'main', $result['data']['default_branch'] );

		$limited = $this->make_controls(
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
		)->process_return_branch_list_request( $request );

		self::assertFalse( $limited['successful'] );
		self::assertSame( 'lookup_rate_limited', $limited['code'] );
		self::assertArrayHasKey( 'rate_limit', $limited['data'] );
	}

	public function test_no_js_list_branches_and_select_branch_round_trip(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			self::branch_lister(
				array( 'main', 'release/2.0', 'staging' ),
				partial: true,
				partial_reason: 'limit',
				message: 'Showing the first part of the branch list.'
			)
		);

		$list_url = $controls->process_admin_post_request(
			'return_to_branch',
			self::return_request(
				$tracking,
				'return_to_branch',
				array(
					'return_branch_action' => 'list_branches',
					'return_branch_filter' => 'rel',
				)
			)
		);
		$query    = self::parse_query( $list_url );
		self::assertSame( '1', $query['ran_booster_return_branches'] ?? null );
		self::assertSame( 'rel', $query['ran_booster_return_branch_filter'] ?? null );

		$_GET = $query;
		$html = self::render_release_section( $controls );
		self::assert_contains_all(
			$html,
			array(
				'release/2.0',
				'Showing the first part of the branch list.',
				'name="select_return_branch"',
			)
		);
		self::assertStringNotContainsString( 'staging', $html );

		$select_query = self::parse_query(
			$controls->process_admin_post_request(
				'return_to_branch',
				self::return_request( $tracking, 'return_to_branch', array( 'select_return_branch' => 'release/2.0' ) )
			)
		);
		self::assertSame( 'release/2.0', $select_query['ran_booster_return_branch'] ?? null );
		self::assertSame( 'return_branch_selected', $select_query['ran_booster_release_result'] ?? null );
	}

	public function test_no_js_list_branches_preserves_typed_branch_and_special_characters_in_query(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls = $this->make_controls(
			$tracking,
			static fn (): bool => true,
			self::branch_lister( array( 'main', 'feat/a&b#1', 'staging' ) )
		);

		$list_url = $controls->process_admin_post_request(
			'return_to_branch',
			self::return_request(
				$tracking,
				'return_to_branch',
				array(
					'target_branch'        => 'feat/a&b#1',
					'return_branch_action' => 'list_branches',
					'return_branch_filter' => 'a&b#1',
				)
			)
		);
		self::assertStringNotContainsString( 'feat/a&b#1', $list_url, 'Special characters & and # must be rawurlencoded in redirect URLs.' );
		$query = self::parse_query( $list_url );
		self::assertSame( 'feat/a&b#1', $query['ran_booster_return_branch'] ?? null );
		self::assertSame( 'a&b#1', $query['ran_booster_return_branch_filter'] ?? null );

		$_GET = $query;
		$html = self::render_release_section( $controls );
		self::assert_contains_all( $html, array( 'value="feat/a&amp;b#1"', 'feat/a&amp;b#1' ) );
		self::assertStringNotContainsString( 'staging', $html );

		$select_url = $controls->process_admin_post_request(
			'return_to_branch',
			self::return_request( $tracking, 'return_to_branch', array( 'select_return_branch' => 'feat/a&b#1' ) )
		);
		self::assertStringNotContainsString( 'feat/a&b#1', $select_url );
		self::assertSame( 'feat/a&b#1', self::parse_query( $select_url )['ran_booster_return_branch'] ?? null );
	}

	public function test_switch_to_branch_credential_errors_link_credentials_only_with_authority_in_ajax_and_no_js_paths(): void {
		$tracking                        = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$tracking->return_lookup_result  = array(
			'successful' => false,
			'code'       => 'provider_credential_rejected',
		);
		$tracking->return_preview_result = array(
			'successful' => false,
			'code'       => 'provider_access_denied',
		);
		$expected_link                   = array(
			'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-55',
			'label' => 'Check saved credentials',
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
					'credential_link' => $expected_link,
				),
			),
			static fn (): array => array(
				'provider'      => 'gh',
				'credential_id' => 'cred-55',
			)
		);
		$ajax_request                    = self::return_request( $tracking, 'return_preflight', array( 'target_branch' => 'main' ) );

		// 1. Authorized (CredentialAuthority::held()): lookup + preflight JSON payloads carry closed credential_link.
		foreach ( array(
			'lookup'    => $controls->process_return_branch_lookup_request( $ajax_request ),
			'preflight' => $controls->process_return_preflight_request( $ajax_request ),
		) as $label => $response ) {
			self::assertFalse( $response['successful'], $label );
			self::assertSame( $expected_link, $response['data']['credential_link'] ?? null, $label );
		}

		// 2. Authorized no-JS List branches renders the credential link inside the picker status.
		$_GET            = self::parse_query(
			$controls->process_admin_post_request(
				'return_to_branch',
				self::return_request( $tracking, 'return_to_branch', array( 'return_branch_action' => 'list_branches' ) )
			)
		);
		$authorized_html = self::render_release_section( $controls );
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

			$unauthorized_html = self::render_release_section( $controls );
		} finally {
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
		self::assertStringContainsString( 'The Git provider rejected the selected credential. Replace or update it.', $unauthorized_html );
		self::assert_omits_all( $unauthorized_html, array( 'Check saved credentials', 'cred-55' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_to_branch_links_general_credentials_tab_when_public_repo_has_both_assigned_and_distinct_default_lookup_credential(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_repository_admin_nonce_result'] = 1;
		$GLOBALS['ran_booster_test_capabilities']             = array(
			'manage_options'   => true,
			'activate_plugins' => true,
			'update_plugins'   => true,
		);
		$host_db = new HostSelectionDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated bootstrap test supplies WordPress's global database prefix and unlocked auto_updater.lock reads.
		$GLOBALS['wpdb'] = new class( $host_db ) extends wpdb {
			public string $prefix      = 'wp_';
			public string $base_prefix = 'wp_';
			public string $options     = 'wp_options';
			public string $last_error  = '';
			public string $basename;

			public function __construct( private HostSelectionDatabase $inner ) {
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

				return str_contains( $query, 'active_plugins' ) || in_array( 'active_plugins', $args, true )
					? $this->inner->prepare( $query, ...$args )
					: $query;
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): ?string {
				return str_contains( (string) $query, 'active_plugins' ) ? $this->inner->get_var( $query, $x, $y ) : null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
				return str_contains( (string) $query, 'active_plugins' ) ? $this->inner->get_row( $query, $output, $y ) : null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				return str_contains( (string) $query, 'active_plugins' ) ? $this->inner->get_results( $query, $output ) : array();
			}
		};

		$provider = new class() implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}

			public function cleanup_archive( PreparedArchive $archive ): void {
				unset( $archive );
			}
		};

		$run_case = function ( bool $is_private, string $assigned_credential_id, ?string $default_lookup_credential_id ) use ( $provider ): array {
			$container = new CoreContainer();
			$booster   = new Booster( $container );
			$database  = $this->createStub( Database::class );
			$database->method( 'is_ready' )->willReturn( true );

			$package = Plugin::from_wp_array(
				'example/example.php',
				array(
					'Name'    => 'Example',
					'Version' => '1.0.0',
				)
			);
			$package->set_repository(
				new ManagedRepository(
					'gh',
					'owner/repo',
					'repo-42',
					'main',
					$is_private,
					'' !== $assigned_credential_id ? $assigned_credential_id : null
				)
			);
			$package->set_source( PackageSource::RELEASE_ASSET, 4 );
			$package->set_adoption_token( AdoptionIdentity::create( 'gh', 'repo-42' ) );

			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

			$lookup_store = new InMemoryPublicRepositoryLookupProfileStore();
			if ( null !== $default_lookup_credential_id ) {
				$lookup_store->profiles['gh'] = $default_lookup_credential_id;
			}

			$secrets_path = sys_get_temp_dir() . '/ran-booster-switch-cred-' . bin2hex( random_bytes( 8 ) ) . '.php';
			try {
				( new BoosterServiceProvider() )->register(
					$container,
					$booster,
					( require dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ),
					$GLOBALS['wpdb']->basename
				);
				$container->bind(
					SecretsFile::class,
					new SecretsFile(
						$secrets_path,
						array(),
						ShippedSecretPolicyCatalog::create(),
						new InMemorySiteKeyStore( $secrets_path )
					)
				);
				$container->bind( Booster::class, $booster );
				$container->bind( Database::class, $database );
				$container->bind( DeploymentAttemptRepository::class, new DeploymentAttemptRepository( $GLOBALS['wpdb'], database_lifecycle: $database ) );
				$container->bind( PluginRepository::class, $plugins );
				$container->bind( PublicRepositoryLookupProfileStore::class, $lookup_store );
				$registry = GitHubSupplierState::apply(
					new ProviderRegistry( array( $provider ) ),
					ProviderRegistry::GITHUB_BUNDLED
				);
				$registry->seal();
				$container->bind( ProviderRegistry::class, $registry );

				$controls = $container->make( ReleaseManagementControls::class );
				$nonce    = \RAN\Admin\ReleaseManagement\wp_create_nonce(
					$container->make( \RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade::class )->nonce_action( 'return_preflight', 'plugin', 'example/example.php', 4 )
				);

				return $controls->process_return_preflight_request(
					array(
						'expected_type'            => 'plugin',
						'expected_identifier'      => 'example/example.php',
						'expected_source_revision' => '4',
						'target_branch'            => 'main',
						'_wpnonce'                 => $nonce,
					)
				);
			} finally {
				if ( is_file( $secrets_path ) ) {
					unlink( $secrets_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temp file cleanup.
				}
			}
		};

		$base_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$cases    = array(
			'public ambiguous'     => array( false, 'cred-assigned', 'cred-default-lookup', $base_url, true ),
			'private assigned'     => array( true, 'cred-assigned', 'cred-default-lookup', $base_url . '&replace_credential=cred-assigned', false ),
			'public assigned only' => array( false, 'cred-assigned', null, $base_url . '&replace_credential=cred-assigned', false ),
			'public lookup only'   => array( false, '', 'cred-default-lookup', $base_url . '&replace_credential=cred-default-lookup', false ),
			'public same id'       => array( false, 'cred-shared', 'cred-shared', $base_url . '&replace_credential=cred-shared', false ),
		);
		foreach ( $cases as $label => list( $is_private, $assigned, $default_lookup, $expected_url, $forbid_replace ) ) {
			$preview = $run_case( $is_private, $assigned, $default_lookup );
			self::assertFalse( $preview['successful'], $label );
			self::assertSame( 'provider_credential_rejected', $preview['code'], $label );
			self::assertSame( $expected_url, $preview['data']['credential_link']['url'] ?? null, $label );
			if ( $forbid_replace ) {
				self::assertStringNotContainsString( 'replace_credential=', (string) ( $preview['data']['credential_link']['url'] ?? '' ), $label );
			}
		}
	}

	private static function render_release_section( ReleaseManagementControls $controls ): string {
		$package = new PackageProjection( 'release_asset', 'plugin' );
		ob_start();
		try {
			$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	private static function return_request( ReleaseTrackingFacadeDouble $tracking, string $nonce_operation, array $extra = array() ): array {
		$status = $tracking->status( 'plugin', 'example/example.php' );

		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => $status->identifier(),
			'expected_source_revision' => (string) $status->source_revision(),
			'_wpnonce'                 => 'nonce-for-' . $tracking->nonce_action( $nonce_operation, 'plugin', $status->identifier(), $status->source_revision() ),
		) + $extra;
	}

	/** @return array<int|string, mixed> */
	private static function parse_query( string $url ): array {
		$parts = wp_parse_url( $url );
		self::assertIsArray( $parts );
		$query = array();
		parse_str( (string) ( $parts['query'] ?? '' ), $query );

		return $query;
	}

	/**
	 * @param list<string> $branches
	 * @return callable(string, string, int): array{success: bool, status: int, data: array<string, mixed>}
	 */
	private static function branch_lister(
		array $branches,
		bool $partial = false,
		?string $partial_reason = null,
		string $message = ''
	): callable {
		return static fn (): array => array(
			'success' => true,
			'status'  => 200,
			'data'    => array(
				'branches'       => $branches,
				'default_branch' => 'main',
				'partial'        => $partial,
				'partial_reason' => $partial_reason,
				'message'        => $message,
			),
		);
	}
}
