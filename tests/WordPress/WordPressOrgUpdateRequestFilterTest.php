<?php
/**
 * Unit tests for WordPressOrgUpdateRequestFilter endpoint matching and managed-package stripping.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressOrgUpdateRequestFilter;
use RuntimeException;

require_once __DIR__ . '/WordPressOrgUpdateRequestFilterWordPressFunctions.php';

/** Verifies WordPressOrgUpdateRequestFilter exact URL matching, managed-package redaction, and storage-failure fallback. */
#[CoversClass( WordPressOrgUpdateRequestFilter::class )]
final class WordPressOrgUpdateRequestFilterTest extends TestCase {

	private const string PLUGIN_ENDPOINT = 'https://api.wordpress.org/plugins/update-check/1.1/';
	private const string THEME_ENDPOINT  = 'https://api.wordpress.org/themes/update-check/1.1/';

	public function test_filters_managed_plugins_and_themes_from_valid_requests(): void {
		$filter      = $this->make_filter( managed: true );
		$plugin_args = $filter->plugins(
			array(
				'body' => array(
					'plugins' => \RAN\WordPress\wp_json_encode(
						array(
							'plugins' => array(
								'managed/plugin.php' => array(),
								'ran-booster/ran-booster.php' => array(),
								'other/plugin.php'   => array(),
							),
							'active'  => array( 'managed/plugin.php', 'ran-booster/ran-booster.php', 'other/plugin.php' ),
						)
					),
				),
			),
			self::PLUGIN_ENDPOINT
		);
		$plugins     = json_decode( $plugin_args['body']['plugins'], true );
		self::assertSame( array( array( 'other/plugin.php' ), array( 'other/plugin.php' ), '{"plugins":{"other\/plugin.php":[]},"active":["other\/plugin.php"]}' ), array( array_keys( $plugins['plugins'] ), $plugins['active'], $plugin_args['body']['plugins'] ) );

		$theme_args = $filter->themes(
			array(
				'body' => array(
					'themes' => \RAN\WordPress\wp_json_encode(
						array(
							'themes' => array(
								'managed-theme' => array(),
								'other-theme'   => array(),
							),
							'active' => 'managed-theme',
						)
					),
				),
			),
			self::THEME_ENDPOINT
		);
		$themes     = json_decode( $theme_args['body']['themes'], true );
		self::assertSame( array( 'other-theme' ), array_keys( $themes['themes'] ) );
		self::assertArrayNotHasKey( 'active', $themes );
	}

	#[TestWith( array( 'plugins', self::PLUGIN_ENDPOINT ), 'plugin HTTPS' )]
	#[TestWith( array( 'plugins', 'http://api.wordpress.org/plugins/update-check/1.1/' ), 'plugin HTTP' )]
	#[TestWith( array( 'themes', 'https://API.WORDPRESS.ORG/themes/update-check/1.1/' ), 'theme DNS case variant' )]
	public function test_filters_only_exact_word_press_org_update_endpoints( string $method, string $url ): void {
		$args = 'plugins' === $method
			? array( 'body' => array( 'plugins' => '{"plugins":{"managed/plugin.php":{}},"active":["managed/plugin.php"]}' ) )
			: array( 'body' => array( 'themes' => '{"themes":{"managed-theme":{}},"active":"managed-theme"}' ) );
		self::assertNotSame( $args, $this->make_filter( managed: true )->{$method}( $args, $url ) );
	}

	#[DataProvider( 'non_exact_update_endpoints' )]
	public function test_leaves_non_exact_word_press_org_update_urls_unchanged( string $method, string $url ): void {
		$args = 'plugins' === $method
			? array( 'body' => array( 'plugins' => '{"plugins":{"managed/plugin.php":{},"ran-booster/ran-booster.php":{}},"active":["managed/plugin.php","ran-booster/ran-booster.php"]}' ) )
			: array( 'body' => array( 'themes' => '{"themes":{"managed-theme":{}},"active":"managed-theme"}' ) );
		self::assertSame( $args, $this->make_filter( managed: true )->{$method}( $args, $url ) );
	}

	/** @return array<string, array{'plugins'|'themes', string}> */
	public static function non_exact_update_endpoints(): array {
		return array(
			'endpoint prefix' => array( 'plugins', self::PLUGIN_ENDPOINT . 'extra' ),
			'user info'       => array( 'plugins', 'https://user@api.wordpress.org/plugins/update-check/1.1/' ),
			'user and pass'   => array( 'plugins', 'https://user:pass@api.wordpress.org/plugins/update-check/1.1/' ),
			'explicit port'   => array( 'plugins', 'https://api.wordpress.org:443/plugins/update-check/1.1/' ),
			'query'           => array( 'plugins', self::PLUGIN_ENDPOINT . '?request=1' ),
			'empty query'     => array( 'plugins', self::PLUGIN_ENDPOINT . '?' ),
			'fragment'        => array( 'plugins', self::PLUGIN_ENDPOINT . '#request' ),
			'empty fragment'  => array( 'plugins', self::PLUGIN_ENDPOINT . '#' ),
			'suffix host'     => array( 'plugins', 'https://api.wordpress.org.example/plugins/update-check/1.1/' ),
			'lookalike host'  => array( 'plugins', 'https://api.wordpress.org.evil/plugins/update-check/1.1/' ),
			'other version'   => array( 'plugins', 'https://api.wordpress.org/plugins/update-check/1.2/' ),
			'other path'      => array( 'themes', self::PLUGIN_ENDPOINT ),
			'malformed URL'   => array( 'themes', 'https://api.wordpress.org:bad/themes/update-check/1.1/' ),
		);
	}

	public function test_malformed_requests_return_the_incoming_value_unchanged(): void {
		$filter = $this->make_filter();
		foreach ( array( null, 'previous-filter-result', array(), array( 'body' => 'invalid' ), array( 'body' => array() ), array( 'body' => array( 'plugins' => '{' ) ), array( 'body' => array( 'plugins' => '{"plugins":[],"active":"invalid"}' ) ), array( 'body' => array( 'themes' => '{"themes":[],"active":[]}' ) ) ) as $args ) {
			self::assertSame( $args, $filter->plugins( $args, self::PLUGIN_ENDPOINT ) );
			self::assertSame( $args, $filter->themes( $args, self::THEME_ENDPOINT ) );
		}
	}

	public function test_storage_failure_and_unsupported_database_preserve_unmanaged_updates(): void {
		$with_booster = array( 'body' => array( 'plugins' => '{"plugins":{"managed\/plugin.php":{},"ran-booster\/ran-booster.php":{},"other\/plugin.php":{}},"active":["managed\/plugin.php","ran-booster\/ran-booster.php","other\/plugin.php"]}' ) );
		$only_booster = array( 'body' => array( 'plugins' => '{"plugins":{"ran-booster\/ran-booster.php":{}},"active":["ran-booster\/ran-booster.php"]}' ) );
		$unmanaged    = array( 'body' => array( 'plugins' => '{"plugins":{"managed\/plugin.php":{},"other\/plugin.php":{}},"active":["managed\/plugin.php","other\/plugin.php"]}' ) );
		$theme_args   = array( 'body' => array( 'themes' => '{"themes":{"managed-theme":{},"other-theme":{}},"active":"managed-theme"}' ) );

		$unused_plugins = $this->createMock( PluginRepository::class );
		$unused_plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$unused_themes = $this->createMock( ThemeRepository::class );
		$unused_themes->expects( self::never() )->method( 'all_booster_themes' );

		foreach ( array(
			$this->make_filter( repo_throws: true ),
			$this->make_filter( supported: new RuntimeException( 'database details' ) ),
			$this->make_filter( supported: false, plugins: $unused_plugins, themes: $unused_themes ),
		) as $filter ) {
			self::assertSame( '{"plugins":{"managed\/plugin.php":[],"other\/plugin.php":[]},"active":["managed\/plugin.php","other\/plugin.php"]}', $filter->plugins( $with_booster, self::PLUGIN_ENDPOINT )['body']['plugins'] );
			self::assertSame( '{"plugins":{},"active":[]}', $filter->plugins( $only_booster, self::PLUGIN_ENDPOINT )['body']['plugins'] );
			self::assertSame( $unmanaged, $filter->plugins( $unmanaged, self::PLUGIN_ENDPOINT ) );
			self::assertSame( $theme_args, $filter->themes( $theme_args, self::THEME_ENDPOINT ) );
		}
	}

	public function test_removing_all_managed_entries_preserves_empty_json_object_and_strips_duplicate_active_entries(): void {
		$filter      = $this->make_filter( managed: true );
		$plugin_args = array( 'body' => array( 'plugins' => '{"plugins":{"managed\/plugin.php":{},"ran-booster\/ran-booster.php":{}},"active":["managed\/plugin.php","ran-booster\/ran-booster.php","managed\/plugin.php"]}' ) );
		$theme_args  = array( 'body' => array( 'themes' => '{"themes":{"managed-theme":{}},"active":"managed-theme"}' ) );
		self::assertSame( '{"plugins":{},"active":[]}', $filter->plugins( $plugin_args, self::PLUGIN_ENDPOINT )['body']['plugins'] );
		self::assertSame( '{"themes":{}}', $filter->themes( $theme_args, self::THEME_ENDPOINT )['body']['themes'] );
	}

	private function make_filter( bool $managed = false, bool|\Throwable $supported = true, bool $repo_throws = false, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null ): WordPressOrgUpdateRequestFilter {
		$database = $this->createStub( Database::class );
		$supported instanceof \Throwable ? $database->method( 'is_supported' )->willThrowException( $supported ) : $database->method( 'is_supported' )->willReturn( $supported );

		if ( null === $plugins ) {
			$plugins = $this->createStub( PluginRepository::class );
			if ( $repo_throws ) {
				$plugins->method( 'all_booster_plugins' )->willThrowException( new RuntimeException( 'database details' ) );
			} elseif ( $managed ) {
				$plugins->method( 'all_booster_plugins' )->willReturn( array( 'managed/plugin.php' => new \stdClass() ) );
			}
		}
		if ( null === $themes ) {
			$themes = $this->createStub( ThemeRepository::class );
			if ( $repo_throws ) {
				$themes->method( 'all_booster_themes' )->willThrowException( new RuntimeException( 'database details' ) );
			} elseif ( $managed ) {
				$themes->method( 'all_booster_themes' )->willReturn( array( 'managed-theme' => new \stdClass() ) );
			}
		}

		return new WordPressOrgUpdateRequestFilter( $database, $plugins, $themes, 'ran-booster/ran-booster.php' );
	}
}
