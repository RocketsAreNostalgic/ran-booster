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

	public function test_listed_plugins_are_rejected_even_with_false_or_active_provider_update_uri(): void {
		$eligibility = new PackageConnectionEligibility(
			array( self::github(), self::bitbucket() ),
			self::record(
				array( 'listed-update/listed-update.php' => (object) array( 'new_version' => '2.0' ) ),
				array( 'listed-current/listed-current.php' => (object) array( 'new_version' => '1.0' ) )
			)
		);

		foreach ( array( 'listed-update/listed-update.php', 'listed-current/listed-current.php' ) as $listed ) {
			self::assertNull( $eligibility->connection( $listed, '' ), $listed . ' with empty Update URI' );
			self::assertNull( $eligibility->connection( $listed, 'false' ), $listed . ' with Update URI: false' );
			self::assertNull( $eligibility->connection( $listed, 'https://github.com/owner/repo' ), $listed . ' with GitHub Update URI' );
			self::assertNull( $eligibility->connection( $listed, 'https://bitbucket.org/workspace/repo' ), $listed . ' with Bitbucket Update URI' );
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
				'response'     => array(),
			),
			'missing response'    => (object) array(
				'last_checked' => 1764806400,
				'no_update'    => array(),
			),
			'last_checked false'  => (object) array(
				'last_checked' => false,
				'response'     => array(),
				'no_update'    => array(),
			),
			'last_checked zero'   => (object) array(
				'last_checked' => 0,
				'response'     => array(),
				'no_update'    => array(),
			),
			'last_checked neg'    => (object) array(
				'last_checked' => -1,
				'response'     => array(),
				'no_update'    => array(),
			),
			'non-array response'  => (object) array(
				'last_checked' => 1764806400,
				'response'     => 'invalid',
				'no_update'    => array(),
			),
			'non-array no_update' => (object) array(
				'last_checked' => 1764806400,
				'response'     => array(),
				'no_update'    => (object) array(),
			),
		);

		foreach ( $incomplete_records as $label => $record ) {
			$eligibility = new PackageConnectionEligibility( array( self::github() ), $record );

			self::assertNull( $eligibility->connection( 'hand-built/hand-built.php', '' ), $label );
			self::assertSame( self::NONE, $eligibility->connection( 'hand-built/hand-built.php', 'false' ), 'Rule 2 needs no update check: ' . $label );
			self::assertSame( self::match( 'gh', 'owner/repo' ), $eligibility->connection( 'hand-built/hand-built.php', 'https://github.com/owner/repo' ), 'Rule 1 needs no update check: ' . $label );
		}

		// A completed check with empty lists still qualifies an unlisted plugin with no Update URI.
		$completed = new PackageConnectionEligibility(
			array( self::github() ),
			(object) array(
				'last_checked' => 1764806400,
				'response'     => array(),
				'no_update'    => array(),
			)
		);
		self::assertSame( self::NONE, $completed->connection( 'hand-built/hand-built.php', '' ) );
	}

	public function test_supported_plugin_file_and_repository_validators_match_canonical_bounds(): void {
		$folder_101 = str_repeat( 'a', 101 );
		$folder_191 = str_repeat( 'b', 191 );
		$folder_192 = str_repeat( 'c', 192 );
		$file_255   = $folder_191 . '/' . str_repeat( 'f', 59 ) . '.php';
		$file_256   = $folder_191 . '/' . str_repeat( 'f', 60 ) . '.php';

		foreach ( array( 'my-plugin/my-plugin.php', 'My_Plugin/Main.File.php', $folder_101 . '/main.php', $folder_191 . '/main.php', $file_255 ) as $file ) {
			self::assertTrue( PackageConnectionEligibility::is_supported_plugin_file( $file ), $file );
		}
		foreach ( array( 'hello.php', 'a/b/c.php', '../x/x.php', 'x/../x.php', 'x/x.txt', "x/x.php\n", '.x/x.php', 'x/<b>.php', 'folder./x.php', 'con/x.php', $folder_192 . '/main.php', $file_256, '' ) as $file ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_plugin_file( $file ), $file );
		}

		$long_repo = 'owner/' . str_repeat( 'r', 120 );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( 'owner/repo.name_1' ) );
		self::assertTrue( PackageConnectionEligibility::is_supported_repository( $long_repo ) );
		foreach ( array( 'owner', 'owner/repo/extra', '../repo', 'owner/.', 'owner/..', 'owner/"><script>', "owner/repo\n", 'owner/' . str_repeat( 'r', 510 ), '' ) as $repository ) {
			self::assertFalse( PackageConnectionEligibility::is_supported_repository( $repository ), $repository );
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
