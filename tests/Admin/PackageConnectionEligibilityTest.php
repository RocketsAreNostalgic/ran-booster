<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\PackageConnectionEligibility;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;

final class PackageConnectionEligibilityTest extends TestCase {

	private const NONE = array(
		'provider'   => '',
		'repository' => '',
	);

	/** @return array<string, array{string, array{provider: string, repository: string}|null}> */
	public static function update_uri_matrix(): array {
		return array(
			'GitHub repository'                       => array( 'https://github.com/Owner/my-plugin', self::match( 'gh', 'Owner/my-plugin' ) ),
			'GitHub repository, trailing slash'       => array( 'https://github.com/owner/my-plugin/', self::match( 'gh', 'owner/my-plugin' ) ),
			'GitHub clone URL'                        => array( 'https://github.com/owner/my-plugin.git', self::match( 'gh', 'owner/my-plugin' ) ),
			'GitHub host in another case'             => array( '  HTTPS://GitHub.com/owner/my.plugin_2 ', self::match( 'gh', 'owner/my.plugin_2' ) ),
			'GitHub dot-prefixed repository'          => array( 'https://github.com/github/.github', self::match( 'gh', 'github/.github' ) ),
			'Bitbucket while its extension is active' => array( 'https://bitbucket.org/workspace/repo', self::match( 'bb', 'workspace/repo' ) ),
			'false'                                   => array( 'false', self::NONE ),
			'FALSE in another case'                   => array( ' False ', self::NONE ),
			'WordPress.org'                           => array( 'https://wordpress.org/plugins/akismet/', null ),
			'w.org'                                   => array( 'w.org/plugin/akismet', null ),
			'vendor site'                             => array( 'https://vendor.example/updates/my-plugin', null ),
			'GitHub owner only'                       => array( 'https://github.com/owner', null ),
			'GitLab nested group path'                => array( 'https://gitlab.com/group/team/site', self::match( 'gl', 'group/team/site' ) ),
			'GitHub deeper path (provider-neutral, validated on submit)' => array( 'https://github.com/owner/repo/releases', self::match( 'gh', 'owner/repo/releases' ) ),
			'GitHub dot-segment deeper path'          => array( 'https://github.com/owner/repo/../releases', null ),
			'GitHub lookalike host'                   => array( 'https://github.com.example/owner/repo', null ),
			'GitHub subdomain'                        => array( 'https://www.github.com/owner/repo', null ),
			'GitHub with query'                       => array( 'https://github.com/owner/repo?x=1', null ),
			'GitHub with credentials'                 => array( 'https://user@github.com/owner/repo', null ),
			'GitHub encoded markup'                   => array( 'https://github.com/owner/%3Cscript%3E', null ),
			'not a URL'                               => array( 'my-plugin', null ),
		);
	}

	/** @param array{provider: string, repository: string}|null $expected */
	#[DataProvider( 'update_uri_matrix' )]
	public function test_an_update_uri_offers_a_link_only_for_an_active_provider_repository_or_false( string $update_uri, ?array $expected ): void {
		$eligibility = new PackageConnectionEligibility( array( self::github(), self::bitbucket(), self::gitlab() ), self::record() );

		self::assertSame( $expected, $eligibility->connection( 'my-plugin/my-plugin.php', $update_uri ) );
	}

	public function test_an_inactive_provider_repository_gets_no_link(): void {
		$eligibility = new PackageConnectionEligibility( array( self::github() ), self::record() );

		self::assertNull( $eligibility->connection( 'repo/repo.php', 'https://bitbucket.org/workspace/repo' ) );
		self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'repo/repo.php', 'https://github.com/owner/repo' ) );
	}

	public function test_without_an_update_uri_only_a_checked_unlisted_plugin_gets_a_link(): void {
		$eligibility = new PackageConnectionEligibility(
			array( self::github() ),
			self::record(
				array( 'listed-update/listed-update.php' => (object) array( 'new_version' => '2.0' ) ),
				array( 'listed-current/listed-current.php' => (object) array( 'new_version' => '1.0' ) ),
				array(
					'hand-built/hand-built.php'         => '1.2.3',
					'no-version/no-version.php'         => '',
					'listed-update/listed-update.php'   => '1.0',
					'listed-current/listed-current.php' => '1.0',
				)
			)
		);

		self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', '', '1.2.3' ) );
		self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', '   ', '1.2.3' ) );
		self::assertSame( self::NONE, $eligibility->connection( 'no-version/no-version.php', '', '' ), 'A checked plugin with an omitted Version header qualifies.' );
		self::assertNull( $eligibility->connection( 'hand-built/hand-built.php', '', '1.2.4' ), 'A stale checked version must not qualify Rule 3.' );
		self::assertNull( $eligibility->connection( 'hand-built/hand-built.php', '', null ), 'An unavailable Version header must not qualify Rule 3.' );
		self::assertNull( $eligibility->connection( 'newly-installed/newly-installed.php', '', '1.0.0' ), 'A plugin absent from checked (e.g. failed HTTP check) must not qualify Rule 3.' );
		self::assertNull( $eligibility->connection( 'listed-update/listed-update.php', '', '1.0' ), 'An offered update means someone else updates it.' );
		self::assertNull( $eligibility->connection( 'listed-current/listed-current.php', '', '1.0' ), 'A current listing means someone else updates it.' );
	}

	public function test_listed_plugins_are_rejected_even_with_false_or_active_provider_update_uri(): void {
		$eligibility = new PackageConnectionEligibility(
			array( self::github(), self::bitbucket() ),
			self::record(
				array( 'listed-update/listed-update.php' => (object) array( 'new_version' => '2.0' ) ),
				array( 'listed-current/listed-current.php' => (object) array( 'new_version' => '1.0' ) ),
				array(
					'listed-update/listed-update.php'   => '1.0',
					'listed-current/listed-current.php' => '1.0',
				)
			)
		);

		foreach ( array( 'listed-update/listed-update.php', 'listed-current/listed-current.php' ) as $listed ) {
			self::assertNull( $eligibility->connection( $listed, '', '1.0' ), $listed . ' with empty Update URI' );
			self::assertNull( $eligibility->connection( $listed, 'false', '1.0' ), $listed . ' with Update URI: false' );
			self::assertNull( $eligibility->connection( $listed, 'https://github.com/owner/repo', '1.0' ), $listed . ' with GitHub Update URI' );
			self::assertNull( $eligibility->connection( $listed, 'https://bitbucket.org/workspace/repo', '1.0' ), $listed . ' with Bitbucket Update URI' );
		}
	}

	public function test_before_wordpress_completes_an_update_check_a_plugin_without_an_update_uri_gets_no_link(): void {
		$incomplete_records = array(
			'false'               => false,
			'null'                => null,
			'empty string'        => '',
			'empty array'         => array(),
			'empty object'        => (object) array(),
			'in-flight check'     => (object) array( 'last_checked' => 1764806400 ),
			'missing no_update'   => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => array(),
			),
			'missing response'    => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'no_update'    => array(),
			),
			'missing checked'     => (object) array(
				'last_checked' => 1764806400,
				'response'     => array(),
				'no_update'    => array(),
			),
			'non-array checked'   => (object) array(
				'last_checked' => 1764806400,
				'checked'      => 'invalid',
				'response'     => array(),
				'no_update'    => array(),
			),
			'non-string version'  => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => 100 ),
				'response'     => array(),
				'no_update'    => array(),
			),
			'stale failed HTTP'   => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'other/other.php' => '1.0.0' ),
				'response'     => array(),
				'no_update'    => array(),
			),
			'stale version'       => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => '0.9.0' ),
				'response'     => array(),
				'no_update'    => array(),
			),
			'last_checked false'  => (object) array(
				'last_checked' => false,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => array(),
				'no_update'    => array(),
			),
			'last_checked zero'   => (object) array(
				'last_checked' => 0,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => array(),
				'no_update'    => array(),
			),
			'last_checked neg'    => (object) array(
				'last_checked' => -1,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => array(),
				'no_update'    => array(),
			),
			'non-array response'  => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => 'invalid',
				'no_update'    => array(),
			),
			'non-array no_update' => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => array(),
				'no_update'    => (object) array(),
			),
		);

		foreach ( $incomplete_records as $label => $record ) {
			$eligibility = new PackageConnectionEligibility( array( self::github() ), $record );

			self::assertNull( $eligibility->connection( 'hand-built/hand-built.php', '', '1.0.0' ), $label );
			self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', 'false', '1.0.0' ), 'Rule 2 needs no update check: ' . $label );
			self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'hand-built/hand-built.php', 'https://github.com/owner/repo', '1.0.0' ), 'Rule 1 needs no update check: ' . $label );
		}

		// A completed check covering the installed version with empty lists qualifies an unlisted plugin.
		$completed = new PackageConnectionEligibility(
			array( self::github() ),
			(object) array(
				'last_checked' => 1764806400,
				'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
				'response'     => array(),
				'no_update'    => array(),
			)
		);
		self::assertSame( self::NONE, $completed->connection( 'hand-built/hand-built.php', '', '1.0.0' ) );
	}

	public function test_supported_plugin_file_and_repository_validators_match_canonical_bounds(): void {
		$folder_101 = str_repeat( 'a', 101 );
		$folder_191 = str_repeat( 'b', 191 );
		$folder_192 = str_repeat( 'c', 192 );
		$file_255   = $folder_191 . '/' . str_repeat( 'f', 59 ) . '.php';
		$file_256   = $folder_191 . '/' . str_repeat( 'f', 60 ) . '.php';

		foreach ( array( 'my-plugin/my-plugin.php', 'My_Plugin/Main.File.php', 'my-plugin/v1.0_main-file.php', 'my-plugin/0_bootstrap.php', $folder_101 . '/main.php', $folder_191 . '/main.php', $file_255 ) as $file ) {
			self::assertTrue( PackageConnectionEligibility::is_supported_plugin_file( $file ), $file );
		}
		foreach ( array( 'hello.php', 'a/b/c.php', '../x/x.php', 'x/../x.php', 'x/x.txt', 'my-plugin/main.PHP', 'my-plugin/_bootstrap.php', 'my-plugin/m%20ain.php', 'my-plugin/a&amp;b.php', 'my-plugin/a&b.php', 'my-plugin/con.php', "x/x.php\n", "x/a\0b.php", 'x/sub\\file.php', 'my-plugin/ leading.php', 'my-plugin/trailing.php ', "my-plugin/bad\x80.php", "my-plugin/bad\xFF.php", '.x/x.php', 'x/.hidden.php', 'x/.php', 'x/<b>.php', 'folder./x.php', 'con/x.php', $folder_192 . '/main.php', $file_256, '' ) as $file ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_plugin_file( $file ), $file );
		}

		$long_repo = 'owner/' . str_repeat( 'r', 120 );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( 'owner/repo.name_1' ) );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( 'github/.github' ) );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( 'group/team/site' ) );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( 'org/dept/team/project' ) );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( $long_repo ) );
		foreach ( array( 'owner', 'owner//repo', 'group/./repo', 'group/../repo', '../repo', './repo', 'owner/.', 'owner/..', 'owner/"><script>', "owner/repo\n", ' owner/repo', 'owner/ repo', 'owner/' . str_repeat( 'r', 510 ), '' ) as $repository ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_repository( $repository ), $repository );
		}
	}

	public function test_theme_stylesheet_validation_and_update_themes_rules_share_the_same_eligibility(): void {
		$folder_191 = str_repeat( 't', 191 );
		$folder_192 = str_repeat( 't', 192 );

		foreach ( array( 'my-theme', 'My_Theme.2', $folder_191 ) as $stylesheet ) {
			self::assertTrue( PackageConnectionEligibility::is_supported_theme_stylesheet( $stylesheet ), $stylesheet );
			self::assertTrue( PackageConnectionEligibility::is_supported_identifier( 'theme', $stylesheet ), $stylesheet );
		}
		foreach ( array( '', 'nested/subtheme', '../theme', '.hidden', 'theme.', 'con', 'theme name', "theme\n", '<b>theme</b>', $folder_192 ) as $stylesheet ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_theme_stylesheet( $stylesheet ), $stylesheet );
			self::assertFalse( PackageConnectionEligibility::is_supported_identifier( 'theme', $stylesheet ), $stylesheet );
		}
		self::assertTrue( PackageConnectionEligibility::is_supported_identifier( 'plugin', 'my-plugin/my-plugin.php' ) );
		self::assertFalse( PackageConnectionEligibility::is_supported_identifier( 'plugin', 'my-theme' ) );
		self::assertFalse( PackageConnectionEligibility::is_supported_identifier( 'other', 'my-theme' ) );

		$eligibility = new PackageConnectionEligibility(
			array( self::github(), self::bitbucket() ),
			self::record(
				array( 'vendor-theme' => (object) array( 'new_version' => '2.0' ) ),
				array( 'twentytwentyfive' => (object) array( 'new_version' => '1.1' ) ),
				array(
					'custom-theme'     => '1.0.0',
					'no-version-theme' => '',
					'vendor-theme'     => '1.0',
					'twentytwentyfive' => '1.1',
				)
			)
		);

		self::assertSame( self::match( 'gh', 'Owner/my-theme' ), $eligibility->connection( 'my-theme', 'https://github.com/Owner/my-theme', '1.0.0' ) );
		self::assertSame( self::match( 'bb', 'workspace/bb-theme' ), $eligibility->connection( 'bb-theme', 'https://bitbucket.org/workspace/bb-theme', '1.0.0' ) );
		self::assertSame( self::NONE, $eligibility->connection( 'private-theme', 'false', '1.0.0' ) );
		self::assertSame( self::NONE, $eligibility->connection( 'custom-theme', '', '1.0.0' ) );
		self::assertSame( self::NONE, $eligibility->connection( 'no-version-theme', '', '' ) );
		self::assertNull( $eligibility->connection( 'custom-theme', '', '2.0.0' ) );
		self::assertNull( $eligibility->connection( 'unchecked-theme', '', '1.0.0' ) );
		self::assertNull( $eligibility->connection( 'twentytwentyfive', '', '1.1' ) );
		self::assertNull( $eligibility->connection( 'twentytwentyfive', 'false', '1.1' ) );
		self::assertNull( $eligibility->connection( 'twentytwentyfive', 'https://github.com/owner/twentytwentyfive', '1.1' ) );
		self::assertNull( $eligibility->connection( 'vendor-theme', '', '1.0' ) );
		self::assertNull( $eligibility->connection( 'vendor-theme', 'false', '1.0' ) );
		self::assertNull( $eligibility->connection( 'wporg-theme', 'https://wordpress.org/themes/twentytwentyfive/', '1.0' ) );
		self::assertNull( $eligibility->connection( 'third-party', 'https://vendor.example/theme-updates', '1.0' ) );
	}

	public function test_branch_connection_admits_positive_wordpress_org_plugins_and_themes_while_keeping_connection_strict(): void {
		$wporg_plugin_response = (object) array(
			'id'          => 'w.org/plugins/akismet',
			'slug'        => 'akismet',
			'plugin'      => 'akismet/akismet.php',
			'new_version' => '5.4',
			'url'         => 'https://wordpress.org/plugins/akismet/',
			'package'     => 'https://downloads.wordpress.org/plugin/akismet.5.4.zip',
		);
		$wporg_plugin_current  = (object) array(
			'id'          => 'w.org/plugins/classic-editor',
			'slug'        => 'classic-editor',
			'plugin'      => 'classic-editor/classic-editor.php',
			'new_version' => '1.6.7',
			'url'         => 'https://wordpress.org/plugins/classic-editor/',
			'package'     => '',
		);
		$rival_plugin          = (object) array(
			'id'          => 'https://vendor.example/plugins/pro',
			'new_version' => '2.0',
			'url'         => 'https://vendor.example/plugins/pro/',
			'package'     => 'https://cdn.vendor.example/pro-2.0.zip',
		);
		$hybrid_plugin         = (object) array(
			'id'          => 'w.org/plugins/hybrid',
			'new_version' => '2.0',
			'url'         => 'https://wordpress.org/plugins/hybrid/',
			'package'     => 'https://vendor.example/hybrid-pro.zip',
		);
		$lookalike_plugin      = (object) array(
			'new_version' => '2.0',
			'url'         => 'https://wordpress.org.example/plugins/fake/',
			'package'     => 'https://downloads.wordpress.org.example/fake.zip',
		);
		$stub_plugin           = (object) array( 'new_version' => '2.0' );
		$mixed_conflict_rival  = (object) array(
			'url'     => 'https://vendor.example/conflict',
			'package' => 'https://vendor.example/conflict.zip',
		);
		$mixed_conflict_wporg  = (object) array(
			'id'  => 'w.org/plugins/conflict',
			'url' => 'https://wordpress.org/plugins/conflict/',
		);

		$plugin_eligibility = new PackageConnectionEligibility(
			array( self::github() ),
			self::record(
				array(
					'akismet/akismet.php'     => $wporg_plugin_response,
					'rival/rival.php'         => $rival_plugin,
					'hybrid/hybrid.php'       => $hybrid_plugin,
					'lookalike/lookalike.php' => $lookalike_plugin,
					'stub/stub.php'           => $stub_plugin,
					'conflict/conflict.php'   => $mixed_conflict_rival,
				),
				array(
					'classic-editor/classic-editor.php' => $wporg_plugin_current,
					'conflict/conflict.php'             => $mixed_conflict_wporg,
				),
				array(
					'hand-built/hand-built.php' => '1.0.0',
				)
			)
		);

		$wporg_branch = array(
			'provider'      => '',
			'repository'    => '',
			'wordpress_org' => true,
		);

		foreach ( array( 'akismet/akismet.php', 'classic-editor/classic-editor.php' ) as $wporg ) {
			// connection() stays strictly null for Releases and Plugins/Themes row links.
			self::assertNull( $plugin_eligibility->connection( $wporg, '', '1.0' ), $wporg . ' connection()' );
			self::assertTrue( $plugin_eligibility->is_wordpress_org_listed( $wporg ), $wporg . ' is_wordpress_org_listed()' );
			// branch_connection() admits only empty Update URI when branch sources are allowed.
			self::assertSame( $wporg_branch, $plugin_eligibility->branch_connection( $wporg, '', '1.0', true ), $wporg . ' allowed' );
			self::assertSame( $wporg_branch, $plugin_eligibility->branch_connection( $wporg, '   ', '1.0', true ), $wporg . ' whitespace URI' );
			self::assertNull( $plugin_eligibility->branch_connection( $wporg, '', '1.0', false ), $wporg . ' paused' );
			self::assertSame( 'wordpress_org', $plugin_eligibility->branch_ineligible_reason( $wporg, '' ), $wporg . ' paused reason' );
			foreach ( array( 'false', 'https://wordpress.org/plugins/akismet/', 'https://github.com/owner/akismet', 'https://vendor.example/updates' ) as $non_empty_uri ) {
				self::assertNull( $plugin_eligibility->branch_connection( $wporg, $non_empty_uri, '1.0', true ), $wporg . ' with ' . $non_empty_uri );
			}
		}

		foreach ( array( 'rival/rival.php', 'hybrid/hybrid.php', 'lookalike/lookalike.php', 'stub/stub.php', 'conflict/conflict.php' ) as $rival ) {
			self::assertFalse( $plugin_eligibility->is_wordpress_org_listed( $rival ), $rival );
			self::assertNull( $plugin_eligibility->branch_connection( $rival, '', '1.0', true ), $rival );
			self::assertSame( 'external_updater', $plugin_eligibility->branch_ineligible_reason( $rival, '' ), $rival );
		}

		self::assertSame(
			array(
				'provider'      => '',
				'repository'    => '',
				'wordpress_org' => false,
			),
			$plugin_eligibility->branch_connection( 'hand-built/hand-built.php', '', '1.0.0', false )
		);
		self::assertSame( 'external_updater', $plugin_eligibility->branch_ineligible_reason( 'unlisted/unlisted.php', 'https://vendor.example/updates' ) );
		self::assertSame( 'external_updater', $plugin_eligibility->branch_ineligible_reason( 'unlisted/unlisted.php', 'https://wordpress.org/plugins/unlisted/' ) );
		self::assertSame( '', $plugin_eligibility->branch_ineligible_reason( 'unchecked/unchecked.php', '' ) );

		// WordPress Core update_themes entries are associative arrays (not objects) in both response and no_update.
		$theme_eligibility = new PackageConnectionEligibility(
			array( self::github() ),
			(object) array(
				'last_checked' => 1764806400,
				'checked'      => array(
					'twentytwentyfour' => '1.0',
					'twentytwentyfive' => '1.1',
					'vendor-theme'     => '1.0',
					'hybrid-theme'     => '1.0',
					'stub-theme'       => '1.0',
				),
				'response'     => array(
					'twentytwentyfour' => array(
						'theme'       => 'twentytwentyfour',
						'new_version' => '1.2',
						'url'         => 'https://wordpress.org/themes/twentytwentyfour/',
						'package'     => 'https://downloads.wordpress.org/theme/twentytwentyfour.1.2.zip',
					),
					'vendor-theme'     => array(
						'theme'       => 'vendor-theme',
						'new_version' => '2.0',
						'url'         => 'https://vendor.example/themes/vendor-theme/',
						'package'     => 'https://vendor.example/vendor-theme.zip',
					),
					'hybrid-theme'     => array(
						'theme'       => 'hybrid-theme',
						'new_version' => '2.0',
						'url'         => 'https://wordpress.org/themes/hybrid-theme/',
						'package'     => 'https://vendor.example/hybrid-theme.zip',
					),
					'stub-theme'       => array( 'new_version' => '2.0' ),
				),
				'no_update'    => array(
					'twentytwentyfive' => array(
						'theme'       => 'twentytwentyfive',
						'new_version' => '1.1',
						'url'         => 'https://wordpress.org/themes/twentytwentyfive/',
						'package'     => '',
					),
					'id-only-theme'    => array(
						'id' => 'w.org/themes/id-only-theme',
					),
				),
			)
		);

		foreach ( array( 'twentytwentyfour', 'twentytwentyfive', 'id-only-theme' ) as $wporg_theme ) {
			self::assertNull( $theme_eligibility->connection( $wporg_theme, '', '1.0' ), $wporg_theme . ' connection()' );
			self::assertTrue( $theme_eligibility->is_wordpress_org_listed( $wporg_theme ), $wporg_theme );
			self::assertSame( $wporg_branch, $theme_eligibility->branch_connection( $wporg_theme, '', '1.0', true ), $wporg_theme );
			self::assertNull( $theme_eligibility->branch_connection( $wporg_theme, '', '1.0', false ), $wporg_theme . ' paused' );
			self::assertNull( $theme_eligibility->branch_connection( $wporg_theme, 'https://wordpress.org/themes/' . $wporg_theme . '/', '1.0', true ), $wporg_theme . ' non-empty URI' );
			self::assertSame( 'wordpress_org', $theme_eligibility->branch_ineligible_reason( $wporg_theme, '' ), $wporg_theme );
		}

		foreach ( array( 'vendor-theme', 'hybrid-theme', 'stub-theme' ) as $rival_theme ) {
			self::assertFalse( $theme_eligibility->is_wordpress_org_listed( $rival_theme ), $rival_theme );
			self::assertNull( $theme_eligibility->branch_connection( $rival_theme, '', '1.0', true ), $rival_theme );
			self::assertSame( 'external_updater', $theme_eligibility->branch_ineligible_reason( $rival_theme, '' ), $rival_theme );
		}
	}

	/** @return array{provider: string, repository: string} */
	private static function match( string $provider, string $repository ): array {
		return array(
			'provider'   => $provider,
			'repository' => $repository,
		);
	}

	private static function github(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}

	private static function bitbucket(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace' );
	}

	private static function gitlab(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.com/', 'Group' );
	}

	/**
	 * @param array<string, object> $response
	 * @param array<string, object> $no_update
	 * @param array<string, string> $checked
	 */
	private static function record( array $response = array(), array $no_update = array(), array $checked = array() ): object {
		return (object) array(
			'last_checked' => 1764806400,
			'checked'      => $checked,
			'response'     => $response,
			'no_update'    => $no_update,
		);
	}
}
