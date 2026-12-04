<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageConnectionEligibility;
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
			'Bitbucket while its extension is active' => array( 'https://bitbucket.org/workspace/repo', self::match( 'bb', 'workspace/repo' ) ),
			'false'                                   => array( 'false', self::NONE ),
			'FALSE in another case'                   => array( ' False ', self::NONE ),
			'WordPress.org'                           => array( 'https://wordpress.org/plugins/akismet/', null ),
			'w.org'                                   => array( 'w.org/plugin/akismet', null ),
			'vendor site'                             => array( 'https://vendor.example/updates/my-plugin', null ),
			'GitHub owner only'                       => array( 'https://github.com/owner', null ),
			'GitHub deeper path'                      => array( 'https://github.com/owner/repo/releases', null ),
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
		$eligibility = new PackageConnectionEligibility( array( self::github(), self::bitbucket() ), self::record() );

		self::assertSame( $expected, $eligibility->connection( 'my-plugin/my-plugin.php', $update_uri ) );
	}

	public function test_an_inactive_provider_repository_gets_no_link(): void {
		$eligibility = new PackageConnectionEligibility( array( self::github() ), self::record() );

		self::assertNull( $eligibility->connection( 'repo/repo.php', 'https://bitbucket.org/workspace/repo' ) );
		self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'repo/repo.php', 'https://github.com/owner/repo' ) );
	}

	public function test_without_an_update_uri_only_a_plugin_the_update_record_does_not_list_gets_a_link(): void {
		$eligibility = new PackageConnectionEligibility(
			array( self::github() ),
			self::record(
				array( 'listed-update/listed-update.php' => (object) array( 'new_version' => '2.0' ) ),
				array( 'listed-current/listed-current.php' => (object) array( 'new_version' => '1.0' ) )
			)
		);

		self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', '' ) );
		self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', '   ' ) );
		self::assertNull( $eligibility->connection( 'listed-update/listed-update.php', '' ), 'An offered update means someone else updates it.' );
		self::assertNull( $eligibility->connection( 'listed-current/listed-current.php', '' ), 'A current listing means someone else updates it.' );
	}

	public function test_before_wordpress_runs_an_update_check_a_plugin_without_an_update_uri_gets_no_link(): void {
		foreach ( array( false, null, '', array(), (object) array(), (object) array( 'last_checked' => 1764806400 ) ) as $record ) {
			$eligibility = new PackageConnectionEligibility( array( self::github() ), $record );

			self::assertNull( $eligibility->connection( 'hand-built/hand-built.php', '' ) );
			self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', 'false' ), 'Rule 2 needs no update check.' );
			self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'hand-built/hand-built.php', 'https://github.com/owner/repo' ), 'Rule 1 needs no update check.' );
		}
	}

	public function test_the_form_patterns_accept_only_a_foldered_plugin_and_an_owner_repository_pair(): void {
		foreach ( array( 'my-plugin/my-plugin.php', 'My_Plugin/Main.File.php' ) as $file ) {
			self::assertSame( 1, preg_match( PackageConnectionEligibility::PLUGIN_FILE, $file ), $file );
		}
		foreach ( array( 'hello.php', 'a/b/c.php', '../x/x.php', 'x/../x.php', 'x/x.txt', "x/x.php\n", '.x/x.php', 'x/<b>.php', '' ) as $file ) {
			self::assertSame( 0, preg_match( PackageConnectionEligibility::PLUGIN_FILE, $file ), $file );
		}
		self::assertSame( 1, preg_match( PackageConnectionEligibility::REPOSITORY, 'owner/repo.name_1' ) );
		foreach ( array( 'owner', 'owner/repo/extra', '../repo', 'owner/"><script>', "owner/repo\n", '' ) as $repository ) {
			self::assertSame( 0, preg_match( PackageConnectionEligibility::REPOSITORY, $repository ), $repository );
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

	/**
	 * @param array<string, object> $response
	 * @param array<string, object> $no_update
	 */
	private static function record( array $response = array(), array $no_update = array() ): object {
		return (object) array(
			'last_checked' => 1764806400,
			'checked'      => array(),
			'response'     => $response,
			'no_update'    => $no_update,
		);
	}
}
