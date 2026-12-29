<?php
/**
 * Tests for PackagePagePresenter routing, filtering, labels, and confirmation view state.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Theme;
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class PackagePagePresenterTest extends TestCase {
	private const array CONTEXTUAL_TRANSLATIONS = array(
		"Managed package type singular label\004Plugin" => 'Extension',
		"Managed package type plural label\004Plugins"  => 'Extensions',
		"Managed package type singular label\004Theme"  => 'Habillage',
		"Managed package type plural label\004Themes"   => 'Habillages',
	);

	#[Before]
	protected function reset_globals(): void {
		$GLOBALS['ran_booster_admin_view_filters']            = array();
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_package_view_translations']     = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	private static function managed_plugin( string $file, string $repo = 'owner/repo', DeploymentPolicy $policy = DeploymentPolicy::MANUAL, PackageSource $source = PackageSource::BRANCH, int $revision = 1, ?string $token = null ): Plugin {
		$plugin = Plugin::from_wp_array( $file, array_fill_keys( array( 'Name', 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array( 'Network' => false ) );
		$plugin->set_repository( new ManagedRepository( 'gh', $repo, 'repository-1', 'main' ) );
		$plugin->set_deployment_policy( $policy );
		if ( PackageSource::BRANCH !== $source || 1 !== $revision ) {
			$plugin->set_source( $source, $revision );
		}
		if ( null !== $token ) {
			$plugin->set_adoption_token( $token );
		}
		return $plugin;
	}

	/** @return array{search: string, provider: string, source: string, policy: string, attention: string} */
	private static function list_state( string $search = '', string $policy = '', string $attention = '' ): array {
		return array(
			'search'    => $search,
			'provider'  => '',
			'source'    => '',
			'policy'    => $policy,
			'attention' => $attention,
		);
	}

	/**
	 * @param array<string, mixed> $index
	 * @return list<mixed>
	 */
	private static function package_identifiers( array $index ): array {
		/** @var list<Package> $packages */
		$packages = $index['packages'];
		return array_map( static fn ( Package $package ): mixed => $package->get_identifier(), $packages );
	}

	public function test_status_filter_keeps_failed_and_review_updates_from_one_read(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$token                                   = 'gh:repository-1:11111111-1111-4111-8111-111111111111';
		$packages                                = array(
			self::managed_plugin( 'failed/failed.php', 'owner/failed', DeploymentPolicy::AUTOMATIC, token: $token ),
			self::managed_plugin( 'review/review.php', 'owner/review', DeploymentPolicy::MANUAL, token: $token ),
			self::managed_plugin( 'clear/clear.php', 'owner/clear', DeploymentPolicy::AUTOMATIC, token: $token ),
			self::managed_plugin( 'untracked/untracked.php', 'owner/untracked', DeploymentPolicy::AUTOMATIC ),
		);
		$row                                     = static fn ( string $slug, string $status, string $facts ): object => (object) array(
			'context_key'      => hash( 'sha256', "plugin\0$slug/$slug.php\0$token\0" ),
			'subject_type'     => 'plugin',
			'subject_identity' => "$slug/$slug.php",
			'adoption_token'   => $token,
			'status'           => $status,
			'facts'            => $facts,
		);
		$rows                                    = array(
			$row( 'review', 'incomplete', '{"deployment_attempt_id":2,"deployment_resolved_at":null}' ),
			$row( 'failed', 'failed', '{"deployment_attempt_id":1}' ),
			$row( 'clear', 'succeeded', '{"deployment_attempt_id":3}' ),
		);
		$connection                              = new ActivityConnection();
		$view                                    = new DeploymentAdminPresenter( activity_store: new ActivityStore( $connection ) );
		$state                                   = self::list_state( attention: 'failed' );
		$presenter                               = PackagePagePresenter::plugin();

		$connection->read_results = array( $rows, $rows, $rows );
		$index                    = $presenter->index( $packages, array(), $state, $view );
		self::assertSame( array( 'failed/failed.php', 'review/review.php' ), self::package_identifiers( $index ) );
		self::assertTrue( $index['package_attention_enabled'] );
		self::assertSame( 'failed', $index['package_list_state']['attention'] );
		self::assertCount( 1, $connection->queries, 'One decisive read serves the whole list.' );
		self::assertSame( array( 'review/review.php' ), self::package_identifiers( $presenter->index( $packages, array(), self::list_state( policy: 'manual', attention: 'failed' ), $view ) ) );
		self::assertSame( array(), self::package_identifiers( $presenter->index( $packages, array(), self::list_state( search: 'clear', attention: 'failed' ), $view ) ) );

		$GLOBALS['ran_booster_activity_options'] = array();
		$index                                   = $presenter->index( $packages, array(), $state, $view );
		self::assertFalse( $index['package_attention_enabled'] );
		self::assertSame( '', $index['package_list_state']['attention'] );
		self::assertCount( 4, $index['packages'], 'Unreadable Activity drops the filter instead of claiming none failed.' );
	}

	public function test_paused_filter_needs_no_activity_and_branch_cannot_be_chosen_while_paused(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';
		require_once __DIR__ . '/../Support/PackageSourceGateWordPressFunctions.php';
		require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options']       = array();
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		$packages  = array(
			self::managed_plugin( 'paused/paused.php', 'owner/paused' ),
			self::managed_plugin( 'disabled/disabled.php', 'owner/disabled', DeploymentPolicy::DISABLED ),
			self::managed_plugin( 'release/release.php', 'owner/release', source: PackageSource::RELEASE_ASSET ),
		);
		$view      = new DeploymentAdminPresenter( activity_store: new ActivityStore( new ActivityConnection() ) );
		$presenter = PackagePagePresenter::plugin();
		try {
			$index = $presenter->index( $packages, array(), self::list_state( attention: 'paused' ), $view );
			self::assertFalse( $index['package_attention_enabled'] );
			self::assertSame( 'paused', $index['package_list_state']['attention'], 'Paused stays usable when Activity is unreadable.' );
			self::assertSame( array( 'paused/paused.php' ), $index['package_paused'] );
			self::assertSame( array( 'paused/paused.php' ), self::package_identifiers( $index ) );

			$edit = $presenter->edit( $packages[2], array(), null, 'branch' );
			self::assertTrue( $edit['package_source']['choices']['branch']['disabled'] );
			self::assertSame( 'Updates are paused by a site setting.', $edit['package_source']['choices']['branch']['description'] );
			self::assertSame( 'release_asset', $edit['package_source']['selected'], 'A paused branch cannot be selected.' );
			self::assertFalse( $presenter->edit( $packages[0], array(), null, 'branch' )['package_source']['choices']['branch']['disabled'], 'A branch package keeps its own card.' );
			self::assertTrue( $presenter->create( array(), false, false, 'branch' )['package_branch_paused'] );
			self::assertTrue( PackagePagePresenter::theme()->create( array(), false, false, 'branch' )['package_branch_paused'] );
			$GLOBALS['ran_booster_test_environment_type'] = 'local';
			self::assertFalse( $presenter->create( array(), false, false, 'branch' )['package_branch_paused'], 'A development site never warns.' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
			( new ReflectionProperty( \RAN\Deployment\PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
		}
	}

	public function test_plugin_configuration_preserves_plugin_routing(): void {
		$config = PackagePagePresenter::plugin();
		self::assertSame( array( 'plugin', 'Plugin', 'Plugins', 'file', 'ran-booster-plugins', 'ran-booster-plugins-create' ), array( $config->get_type(), $config->get_singular_label(), $config->get_plural_label(), $config->get_identifier_field(), $config->get_page_slug(), $config->get_create_page_slug() ) );
		foreach ( array( 'install', 'update', 'unlink', 'unlink-delete', 'bulk' ) as $operation ) {
			self::assertSame( $operation . '-plugin', $config->get_action( $operation ) );
		}
	}

	public function test_theme_configuration_preserves_theme_routing(): void {
		$config = PackagePagePresenter::theme();
		self::assertSame( array( 'theme', 'Theme', 'Themes', 'stylesheet', 'ran-booster-themes', 'ran-booster-themes-create' ), array( $config->get_type(), $config->get_singular_label(), $config->get_plural_label(), $config->get_identifier_field(), $config->get_page_slug(), $config->get_create_page_slug() ) );
		foreach ( array( 'edit', 'unlink', 'unlink-delete', 'bulk' ) as $operation ) {
			self::assertSame( $operation . '-theme', $config->get_action( $operation ) );
		}
	}

	public function test_package_type_labels_use_contextual_translations_without_changing_machine_values(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = self::CONTEXTUAL_TRANSLATIONS;
		$plugin = PackagePagePresenter::plugin();
		$theme  = PackagePagePresenter::theme();

		self::assertSame( array( 'Extension', 'Extensions', 'Habillage', 'Habillages' ), array( $plugin->get_singular_label(), $plugin->get_plural_label(), $theme->get_singular_label(), $theme->get_plural_label() ) );
		self::assertSame( array( 'plugin', 'file', 'ran-booster-plugins', 'theme', 'stylesheet', 'ran-booster-themes' ), array( $plugin->get_type(), $plugin->get_identifier_field(), $plugin->get_page_slug(), $theme->get_type(), $theme->get_identifier_field(), $theme->get_page_slug() ) );
	}

	public function test_package_type_labels_resolve_translations_available_after_construction(): void {
		$plugin = PackagePagePresenter::plugin();
		$theme  = PackagePagePresenter::theme();

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = self::CONTEXTUAL_TRANSLATIONS;

		self::assertSame( array( 'Extension', 'Extensions', 'Habillage', 'Habillages' ), array( $plugin->get_singular_label(), $plugin->get_plural_label(), $theme->get_singular_label(), $theme->get_plural_label() ) );
	}

	public function test_unsupported_actions_are_rejected(): void {
		$this->expectException( InvalidArgumentException::class );

		PackagePagePresenter::plugin()->get_action( 'publish' );
	}

	public function test_advanced_source_summary_projection_failure_falls_back_to_core_summary(): void {
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_admin_package_advanced_source_summary_projection'] = array(
			static fn (): array => throw new \RuntimeException( 'Extension unavailable.' ),
		);

		$projection = PackagePagePresenter::plugin()->create( array(), false, false, 'branch' )['package_source']['advanced_summary_projection'];

		self::assertSame( array( 'Branch', array(), '' ), array( $projection['heading'], $projection['badges'], $projection['status'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_index_lists_working_copy_packages_from_the_updater_target_folders(): void {
		$base          = sys_get_temp_dir() . '/ran-working-copy-presenter-' . bin2hex( random_bytes( 6 ) );
		$plugin_root   = $base . '/plugins';
		$theme_root    = $base . '/themes';
		$alt_theme_dir = $base . '/alt-themes';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate the WordPress-owned path in a separate process.
		define( 'WP_PLUGIN_DIR', $plugin_root );
		$GLOBALS['ran_booster_credential_usage_theme_roots'] = array(
			''          => $theme_root,
			'bzr-theme' => $alt_theme_dir,
		);
		foreach ( array( $plugin_root . '/git-plugin/.git', $plugin_root . '/svn-plugin/.svn', $plugin_root . '/hello/.git', $plugin_root . '/nested/.git', $plugin_root . '/clean-plugin', $theme_root . '/hg-theme/.hg', $theme_root . '/group/child/.git', $alt_theme_dir . '/bzr-theme/.bzr', $theme_root . '/clean-theme' ) as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable test directory tree.
			mkdir( $dir, 0700, true );
		}
		$theme = static function ( string $slug ): Theme {
			$item = new Theme();
			( new ReflectionProperty( Theme::class, 'stylesheet' ) )->setValue( $item, $slug );
			$item->set_repository( new ManagedRepository( 'gh', 'owner/repo', 'repository-1', 'main' ) );
			return $item;
		};
		$state = self::list_state();
		$view  = new DeploymentAdminPresenter();
		try {
			$plugin_items = array( self::managed_plugin( 'git-plugin/git-plugin.php' ), self::managed_plugin( 'svn-plugin/svn-plugin.php' ), self::managed_plugin( 'hello.php' ), self::managed_plugin( 'nested/sub/plugin.php' ), self::managed_plugin( 'clean-plugin/clean-plugin.php' ) );
			$plugins      = PackagePagePresenter::plugin()->index( $plugin_items, array(), $state, $view );
			$filtered     = PackagePagePresenter::plugin()->index( $plugin_items, array(), self::list_state( search: 'git-plugin' ), $view );
			$themes       = PackagePagePresenter::theme()->index( array( $theme( 'hg-theme' ), $theme( 'bzr-theme' ), $theme( 'group/child' ), $theme( 'clean-theme' ) ), array(), $state, $view );
			self::assertSame( array( 'git-plugin/git-plugin.php', 'svn-plugin/svn-plugin.php' ), $plugins['package_working_copies'] );
			self::assertSame( array( 'git-plugin/git-plugin.php' ), $filtered['package_working_copies'] );
			self::assertSame( array( 'hg-theme', 'bzr-theme' ), $themes['package_working_copies'] );
			self::assertTrue( PackagePagePresenter::plugin()->edit( self::managed_plugin( 'git-plugin/git-plugin.php' ), array(), null, 'branch' )['package_working_copy'] );
			self::assertFalse( PackagePagePresenter::plugin()->edit( self::managed_plugin( 'hello.php' ), array(), null, 'branch' )['package_working_copy'] );
			self::assertFalse( PackagePagePresenter::plugin()->edit( self::managed_plugin( 'clean-plugin/clean-plugin.php' ), array(), null, 'branch' )['package_working_copy'] );
			self::assertTrue( PackagePagePresenter::theme()->edit( $theme( 'bzr-theme' ), array(), null, 'branch' )['package_working_copy'] );
			self::assertFalse( PackagePagePresenter::theme()->edit( $theme( 'group/child' ), array(), null, 'branch' )['package_working_copy'] );
			self::assertFalse( PackagePagePresenter::theme()->edit( $theme( 'clean-theme' ), array(), null, 'branch' )['package_working_copy'] );
		} finally {
			unset( $GLOBALS['ran_booster_credential_usage_theme_roots'] );
			foreach ( array( $plugin_root . '/git-plugin/.git', $plugin_root . '/git-plugin', $plugin_root . '/svn-plugin/.svn', $plugin_root . '/svn-plugin', $plugin_root . '/hello/.git', $plugin_root . '/hello', $plugin_root . '/nested/.git', $plugin_root . '/nested', $plugin_root . '/clean-plugin', $plugin_root, $theme_root . '/hg-theme/.hg', $theme_root . '/hg-theme', $theme_root . '/group/child/.git', $theme_root . '/group/child', $theme_root . '/group', $theme_root . '/clean-theme', $theme_root, $alt_theme_dir . '/bzr-theme/.bzr', $alt_theme_dir . '/bzr-theme', $alt_theme_dir, $base ) as $dir ) {
				if ( is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable test directory cleanup.
					rmdir( $dir );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_edit_resolves_package_confirm_action_internally_without_a_public_filter(): void {
		require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';

		$plugin   = self::managed_plugin( 'example/example.php', source: PackageSource::RELEASE_ASSET, revision: 3 );
		$tracking = new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble(
			\RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable', deployment_policy: 'automatic', installed_version: '1.2.0' )
		);
		$controls = \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture::controls( $tracking );
		$redirect = $controls->process_admin_post_request(
			'change_channel',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'_wpnonce'                 => 'nonce-for-release-tracking-change_channel-plugin-example/example.php-3',
				'release_channel_switch'   => '1',
				'release_channel'          => 'prerelease',
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Isolated unit test without wp_parse_url loaded.
		parse_str( (string) parse_url( $redirect, PHP_URL_QUERY ), $query );
		$_GET = array();
		foreach ( array( 'ran_booster_confirm', 'confirm_channel', '_ran_booster_confirm_nonce' ) as $key ) {
			$_GET[ $key ] = is_string( $query[ $key ] ?? null ) ? $query[ $key ] : '';
		}
		try {
			// A third-party filter on the retired name is never consulted.
			$GLOBALS['ran_booster_admin_view_filters']['ran_booster_admin_package_confirm_action'] = array(
				static fn (): array => array(
					'kind'          => 'arbitrary',
					'heading'       => 'Injected',
					'descriptions'  => array( 'Should never render.' ),
					'confirm_label' => 'Injected',
					'cancel_url'    => 'https://evil.example/',
					'form_action'   => 'https://evil.example/post',
					'hidden_fields' => array(),
				),
			);

			$presenter = PackagePagePresenter::plugin();
			self::assertNull( $presenter->edit( $plugin, array(), null, 'release_asset' )['package_confirm_action'] );

			$confirm = $presenter->edit( $plugin, array(), null, 'release_asset', release_management: $controls )['package_confirm_action'];
			self::assertIsArray( $confirm );
			self::assertSame( array( 'change-release-channel', 'Include preview releases?', array( 'Updates will change from Automatic to Manual.' ) ), array( $confirm['kind'], $confirm['heading'], $confirm['descriptions'] ) );

			$_GET['_ran_booster_confirm_nonce'] = 'forged';
			self::assertNull( $presenter->edit( $plugin, array(), null, 'release_asset', release_management: $controls )['package_confirm_action'] );
		} finally {
			$_GET = array();
		}
	}
}
