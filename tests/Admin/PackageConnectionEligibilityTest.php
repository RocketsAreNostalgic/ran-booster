<?php
/**
 * Unit tests for PackageConnectionEligibility Update URI, update-check, identifier, and branch-connection rules.
 *
 * @package RAN\Booster\Tests
 */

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
		$eligibility = new PackageConnectionEligibility( self::providers( 'gh', 'bb', 'gl' ), self::record() );

		self::assertSame( $expected, $eligibility->connection( 'my-plugin/my-plugin.php', $update_uri ) );
	}

	public function test_an_inactive_provider_repository_gets_no_link(): void {
		$eligibility = new PackageConnectionEligibility( self::providers( 'gh' ), self::record() );

		self::assertNull( $eligibility->connection( 'repo/repo.php', 'https://bitbucket.org/workspace/repo' ) );
		self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'repo/repo.php', 'https://github.com/owner/repo' ) );
	}

	public function test_without_an_update_uri_only_a_checked_unlisted_plugin_gets_a_link(): void {
		$eligibility = new PackageConnectionEligibility(
			self::providers( 'gh' ),
			self::listed_plugins_record(
				array(
					'hand-built/hand-built.php' => '1.2.3',
					'no-version/no-version.php' => '',
				)
			)
		);

		$cases = array(
			'checked unlisted'           => array( 'hand-built/hand-built.php', '', '1.2.3', self::NONE ),
			'whitespace update uri'      => array( 'hand-built/hand-built.php', '   ', '1.2.3', self::NONE ),
			'omitted Version header'     => array( 'no-version/no-version.php', '', '', self::NONE ),
			'stale checked version'      => array( 'hand-built/hand-built.php', '', '1.2.4', null ),
			'unavailable Version header' => array( 'hand-built/hand-built.php', '', null, null ),
			'absent from checked'        => array( 'newly-installed/newly-installed.php', '', '1.0.0', null ),
			'listed with offered update' => array( 'listed-update/listed-update.php', '', '1.0', null ),
			'listed current'             => array( 'listed-current/listed-current.php', '', '1.0', null ),
		);
		foreach ( $cases as $label => [$plugin, $uri, $version, $expected] ) {
			self::assertSame( $expected, $eligibility->connection( $plugin, $uri, $version ), $label );
		}
	}

	public function test_listed_plugins_are_rejected_even_with_false_or_active_provider_update_uri(): void {
		$eligibility = new PackageConnectionEligibility( self::providers( 'gh', 'bb' ), self::listed_plugins_record() );
		$uris        = array(
			'empty Update URI'     => '',
			'Update URI: false'    => 'false',
			'GitHub Update URI'    => 'https://github.com/owner/repo',
			'Bitbucket Update URI' => 'https://bitbucket.org/workspace/repo',
		);
		foreach ( array( 'listed-update/listed-update.php', 'listed-current/listed-current.php' ) as $listed ) {
			foreach ( $uris as $label => $uri ) {
				self::assertNull( $eligibility->connection( $listed, $uri, '1.0' ), $listed . ' with ' . $label );
			}
		}
	}

	public function test_before_wordpress_completes_an_update_check_a_plugin_without_an_update_uri_gets_no_link(): void {
		$base               = array(
			'last_checked' => 1764806400,
			'checked'      => array( 'hand-built/hand-built.php' => '1.0.0' ),
			'response'     => array(),
			'no_update'    => array(),
		);
		$incomplete_records = array(
			'false'               => false,
			'null'                => null,
			'empty string'        => '',
			'empty array'         => array(),
			'empty object'        => (object) array(),
			'in-flight check'     => (object) array( 'last_checked' => 1764806400 ),
			'missing no_update'   => (object) array_diff_key( $base, array( 'no_update' => true ) ),
			'missing response'    => (object) array_diff_key( $base, array( 'response' => true ) ),
			'missing checked'     => (object) array_diff_key( $base, array( 'checked' => true ) ),
			'non-array checked'   => (object) array_replace( $base, array( 'checked' => 'invalid' ) ),
			'non-string version'  => (object) array_replace( $base, array( 'checked' => array( 'hand-built/hand-built.php' => 100 ) ) ),
			'stale failed HTTP'   => (object) array_replace( $base, array( 'checked' => array( 'other/other.php' => '1.0.0' ) ) ),
			'stale version'       => (object) array_replace( $base, array( 'checked' => array( 'hand-built/hand-built.php' => '0.9.0' ) ) ),
			'last_checked false'  => (object) array_replace( $base, array( 'last_checked' => false ) ),
			'last_checked zero'   => (object) array_replace( $base, array( 'last_checked' => 0 ) ),
			'last_checked neg'    => (object) array_replace( $base, array( 'last_checked' => -1 ) ),
			'non-array response'  => (object) array_replace( $base, array( 'response' => 'invalid' ) ),
			'non-array no_update' => (object) array_replace( $base, array( 'no_update' => (object) array() ) ),
		);

		foreach ( $incomplete_records as $label => $record ) {
			$eligibility = new PackageConnectionEligibility( self::providers( 'gh' ), $record );

			self::assertNull( $eligibility->connection( 'hand-built/hand-built.php', '', '1.0.0' ), $label );
			self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', 'false', '1.0.0' ), 'Rule 2 needs no update check: ' . $label );
			self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'hand-built/hand-built.php', 'https://github.com/owner/repo', '1.0.0' ), 'Rule 1 needs no update check: ' . $label );
		}

		// A completed check covering the installed version with empty lists qualifies an unlisted plugin.
		$completed = new PackageConnectionEligibility( self::providers( 'gh' ), (object) $base );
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

		foreach ( array( 'owner/repo.name_1', 'github/.github', 'group/team/site', 'org/dept/team/project', 'owner/' . str_repeat( 'r', 120 ) ) as $repository ) {
			self::assertTrue( PackageConnectionEligibility::is_supported_repository( $repository ), $repository );
		}
		foreach ( array( 'owner', 'owner//repo', 'group/./repo', 'group/../repo', '../repo', './repo', 'owner/.', 'owner/..', 'owner/"><script>', "owner/repo\n", ' owner/repo', 'owner/ repo', 'owner/' . str_repeat( 'r', 510 ), '' ) as $repository ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_repository( $repository ), $repository );
		}
	}

	public function test_theme_stylesheet_validation_and_update_themes_rules_share_the_same_eligibility(): void {
		foreach ( array( 'my-theme', 'My_Theme.2', str_repeat( 't', 191 ) ) as $stylesheet ) {
			self::assertTrue( PackageConnectionEligibility::is_supported_theme_stylesheet( $stylesheet ), $stylesheet );
			self::assertTrue( PackageConnectionEligibility::is_supported_identifier( 'theme', $stylesheet ), $stylesheet );
		}
		foreach ( array( '', 'nested/subtheme', '../theme', '.hidden', 'theme.', 'con', 'theme name', "theme\n", '<b>theme</b>', str_repeat( 't', 192 ) ) as $stylesheet ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_theme_stylesheet( $stylesheet ), $stylesheet );
			self::assertFalse( PackageConnectionEligibility::is_supported_identifier( 'theme', $stylesheet ), $stylesheet );
		}
		self::assertTrue( PackageConnectionEligibility::is_supported_identifier( 'plugin', 'my-plugin/my-plugin.php' ) );
		self::assertFalse( PackageConnectionEligibility::is_supported_identifier( 'plugin', 'my-theme' ) );
		self::assertFalse( PackageConnectionEligibility::is_supported_identifier( 'other', 'my-theme' ) );

		$eligibility = new PackageConnectionEligibility(
			self::providers( 'gh', 'bb' ),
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

		$cases = array(
			'github theme'     => array( 'my-theme', 'https://github.com/Owner/my-theme', '1.0.0', self::match( 'gh', 'Owner/my-theme' ) ),
			'bitbucket theme'  => array( 'bb-theme', 'https://bitbucket.org/workspace/bb-theme', '1.0.0', self::match( 'bb', 'workspace/bb-theme' ) ),
			'update uri false' => array( 'private-theme', 'false', '1.0.0', self::NONE ),
			'checked unlisted' => array( 'custom-theme', '', '1.0.0', self::NONE ),
			'omitted version'  => array( 'no-version-theme', '', '', self::NONE ),
			'stale version'    => array( 'custom-theme', '', '2.0.0', null ),
			'unchecked theme'  => array( 'unchecked-theme', '', '1.0.0', null ),
			'wporg empty uri'  => array( 'twentytwentyfive', '', '1.1', null ),
			'wporg false uri'  => array( 'twentytwentyfive', 'false', '1.1', null ),
			'wporg github uri' => array( 'twentytwentyfive', 'https://github.com/owner/twentytwentyfive', '1.1', null ),
			'vendor empty uri' => array( 'vendor-theme', '', '1.0', null ),
			'vendor false uri' => array( 'vendor-theme', 'false', '1.0', null ),
			'wporg update uri' => array( 'wporg-theme', 'https://wordpress.org/themes/twentytwentyfive/', '1.0', null ),
			'third-party uri'  => array( 'third-party', 'https://vendor.example/theme-updates', '1.0', null ),
		);
		foreach ( $cases as $label => [$theme, $uri, $version, $expected] ) {
			self::assertSame( $expected, $eligibility->connection( $theme, $uri, $version ), $label );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: bool, 3: bool, 4: string}> */
	public static function wordpress_org_entry_matrix(): array {
		return array(
			'plugin response object'      => array( 'response', '{"id":"w.org/plugins/akismet","url":"https://wordpress.org/plugins/akismet/","package":"https://downloads.wordpress.org/plugin/akismet.5.4.zip"}', true, true, 'wordpress_org' ),
			'plugin no_update object'     => array( 'no_update', '{"id":"w.org/plugins/classic-editor","url":"http://wordpress.org/plugins/classic-editor/","package":""}', true, true, 'wordpress_org' ),
			'theme response array'        => array( 'response', '{"theme":"twentytwentyfour","url":"https://wordpress.org/themes/twentytwentyfour/","package":"https://downloads.wordpress.org/theme/twentytwentyfour.1.2.zip"}', false, true, 'wordpress_org' ),
			'theme no_update array'       => array( 'no_update', '{"theme":"twentytwentyfive","url":"https://wordpress.org/themes/twentytwentyfive/","package":""}', false, true, 'wordpress_org' ),
			'theme id-only array'         => array( 'no_update', '{"id":"w.org/themes/id-only-theme"}', false, true, 'wordpress_org' ),
			'rival plugin object'         => array( 'response', '{"id":"https://vendor.example/p","url":"https://vendor.example/p/","package":"https://cdn.vendor.example/p.zip"}', true, false, 'external_updater' ),
			'rival theme array'           => array( 'response', '{"theme":"pro","url":"https://vendor.example/t/","package":"https://vendor.example/t.zip"}', false, false, 'external_updater' ),
			'hybrid wporg id + rival zip' => array( 'response', '{"id":"w.org/plugins/hybrid","url":"https://wordpress.org/plugins/hybrid/","package":"https://vendor.example/hybrid.zip"}', true, false, 'external_updater' ),
			'hybrid theme array'          => array( 'response', '{"url":"https://wordpress.org/themes/h/","package":"https://vendor.example/h.zip"}', false, false, 'external_updater' ),
			'lookalike host'              => array( 'response', '{"url":"https://wordpress.org.example/plugins/fake/","package":"https://downloads.wordpress.org.example/fake.zip"}', true, false, 'external_updater' ),
			'non-http scheme'             => array( 'response', '{"url":"ftp://wordpress.org/plugins/akismet/"}', true, false, 'external_updater' ),
			'url with userinfo'           => array( 'response', '{"url":"https://user@wordpress.org/plugins/akismet/"}', true, false, 'external_updater' ),
			'url with password'           => array( 'response', '{"url":"https://user:pass@wordpress.org/plugins/akismet/"}', true, false, 'external_updater' ),
			'url with port'               => array( 'response', '{"url":"https://wordpress.org:8443/plugins/akismet/"}', true, false, 'external_updater' ),
			'version-only object stub'    => array( 'response', '{"new_version":"2.0"}', true, false, 'external_updater' ),
			'version-only array stub'     => array( 'response', '{"new_version":"2.0"}', false, false, 'external_updater' ),
			'non-string url field'        => array( 'response', '{"url":123}', true, false, 'external_updater' ),
		);
	}

	#[DataProvider( 'wordpress_org_entry_matrix' )]
	public function test_branch_connection_classifies_wordpress_org_vs_rival_entries_while_keeping_connection_strict( string $bucket, string $entry_json, bool $as_object, bool $is_wporg, string $reason ): void {
		$id          = 'pkg/pkg.php';
		$entry       = json_decode( $entry_json, ! $as_object, 512, JSON_THROW_ON_ERROR );
		$record      = self::record( 'response' === $bucket ? array( $id => $entry ) : array(), 'no_update' === $bucket ? array( $id => $entry ) : array(), array( $id => '1.0' ) );
		$eligibility = new PackageConnectionEligibility( self::providers( 'gh' ), $record );
		$expected    = $is_wporg ? self::branch_match( true ) : null;

		self::assertNull( $eligibility->connection( $id, '', '1.0' ) );
		self::assertSame( $is_wporg, $eligibility->is_wordpress_org_listed( $id ) );
		self::assertSame( $expected, $eligibility->branch_connection( $id, '', '1.0', true ) );
		self::assertSame( $expected, $eligibility->branch_connection( $id, '   ', '1.0', true ) );
		self::assertNull( $eligibility->branch_connection( $id, '', '1.0', false ) );
		self::assertSame( $reason, $eligibility->branch_ineligible_reason( $id, '' ) );
		foreach ( array( 'false', 'https://wordpress.org/plugins/akismet/', 'https://github.com/owner/repo' ) as $uri ) {
			self::assertNull( $eligibility->branch_connection( $id, $uri, '1.0', true ), $uri );
		}
	}

	public function test_branch_connection_rejects_conflicting_buckets_and_preserves_unlisted_rules(): void {
		$conflict = new PackageConnectionEligibility(
			self::providers( 'gh' ),
			self::record(
				array( 'c/c.php' => (object) array( 'url' => 'https://vendor.example/c' ) ),
				array(
					'c/c.php' => (object) array(
						'id'  => 'w.org/plugins/c',
						'url' => 'https://wordpress.org/plugins/c/',
					),
				),
				array( 'hand-built/hand-built.php' => '1.0.0' )
			)
		);
		self::assertFalse( $conflict->is_wordpress_org_listed( 'c/c.php' ) );
		self::assertNull( $conflict->branch_connection( 'c/c.php', '', '1.0', true ) );
		self::assertSame( 'external_updater', $conflict->branch_ineligible_reason( 'c/c.php', '' ) );
		self::assertSame( self::branch_match( false ), $conflict->branch_connection( 'hand-built/hand-built.php', '', '1.0.0', false ) );
		self::assertSame( 'external_updater', $conflict->branch_ineligible_reason( 'u/u.php', 'https://vendor.example/u' ) );
		self::assertSame( 'external_updater', $conflict->branch_ineligible_reason( 'u/u.php', 'https://wordpress.org/plugins/u/' ) );
		self::assertSame( '', $conflict->branch_ineligible_reason( 'unchecked/unchecked.php', '' ) );
	}

	public function test_branch_connection_requires_checked_installed_version_for_wordpress_org(): void {
		$plugin_id   = 'akismet/akismet.php';
		$theme_id    = 'twentytwentyfive';
		$unchecked   = 'classic-editor/classic-editor.php';
		$record      = self::record(
			array(
				$plugin_id => (object) array(
					'id'  => 'w.org/plugins/akismet',
					'url' => 'https://wordpress.org/plugins/akismet/',
				),
				$unchecked => (object) array(
					'id'  => 'w.org/plugins/classic-editor',
					'url' => 'https://wordpress.org/plugins/classic-editor/',
				),
			),
			array(
				$theme_id => array(
					'theme' => $theme_id,
					'url'   => 'https://wordpress.org/themes/twentytwentyfive/',
				),
			),
			array(
				$plugin_id => '5.0',
				$theme_id  => '1.1',
			)
		);
		$eligibility = new PackageConnectionEligibility( self::providers( 'gh' ), $record );
		$wporg_match = self::branch_match( true );

		$cases = array(
			'matched plugin'   => array( $plugin_id, '5.0', $wporg_match ),
			'matched theme'    => array( $theme_id, '1.1', $wporg_match ),
			'stale plugin'     => array( $plugin_id, '5.1', null ),
			'stale theme'      => array( $theme_id, '1.2', null ),
			'null version'     => array( $plugin_id, null, null ),
			'unchecked plugin' => array( $unchecked, '1.6', null ),
		);
		foreach ( $cases as $label => [$id, $version, $expected] ) {
			self::assertSame( $expected, $eligibility->branch_connection( $id, '', $version, true ), $label );
		}
	}

	/** @param array<string, string> $extra_checked */
	private static function listed_plugins_record( array $extra_checked = array() ): object {
		return self::record(
			array( 'listed-update/listed-update.php' => (object) array( 'new_version' => '2.0' ) ),
			array( 'listed-current/listed-current.php' => (object) array( 'new_version' => '1.0' ) ),
			$extra_checked + array(
				'listed-update/listed-update.php'   => '1.0',
				'listed-current/listed-current.php' => '1.0',
			)
		);
	}

	/** @return array{provider: string, repository: string} */
	private static function match( string $provider, string $repository ): array {
		return array(
			'provider'   => $provider,
			'repository' => $repository,
		);
	}

	/** @return array{provider: string, repository: string, wordpress_org: bool} */
	private static function branch_match( bool $wordpress_org ): array {
		return array(
			'provider'      => '',
			'repository'    => '',
			'wordpress_org' => $wordpress_org,
		);
	}

	/** @return list<ProviderMetadata> */
	private static function providers( string ...$codes ): array {
		$catalog = array(
			'gh' => array( 'GitHub', 'https://github.com/', 'Owner' ),
			'bb' => array( 'Bitbucket', 'https://bitbucket.org/', 'Workspace' ),
			'gl' => array( 'GitLab', 'https://gitlab.com/', 'Group' ),
		);

		return array_values(
			array_map(
				static fn ( string $code ): ProviderMetadata => new ProviderMetadata( ProviderCode::parse( $code ), ...$catalog[ $code ] ),
				$codes
			)
		);
	}

	/**
	 * @param array<string, mixed>  $response
	 * @param array<string, mixed>  $no_update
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
