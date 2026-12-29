<?php
/**
 * Unit tests for CoreUpdaterProof transient fixture identity and magic-property preservation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use Closure;
use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\AssertsExceptions;

/** Verifies CoreUpdaterProof plugin and theme transient fixtures preserve foreign object identity and readonly errors. */
final class CoreUpdaterTransientFixtureTest extends TestCase {
	use AssertsExceptions;

	public function test_both_transient_fixtures_preserve_foreign_object_identity_and_magic_access(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$filter  = $this->filter( $type );
			$foreign = new class() {
				/** @var array<string, mixed> */
				public array $stored = array();
				/** @var list<string> */
				public array $writes    = array();
				public int $reads       = 0;
				public int $isset_calls = 0;

				public function __isset( string $name ): bool {
					++$this->isset_calls;
					return isset( $this->stored[ $name ] );
				}
				public function &__get( string $name ): mixed {
					++$this->reads;
					return $this->stored[ $name ];
				}
				public function __set( string $name, mixed $value ): void {
					$this->writes[]        = $name;
					$this->stored[ $name ] = $value;
				}
			};
			self::assertSame( array( $foreign, array( 'response' ), 'plugin' === $type ? 2 : 1, 1 ), array( $filter( $foreign ), $foreign->writes, $foreign->reads, $foreign->isset_calls ) );
			self::assertIsArray( $foreign->stored['response'] );
			self::assertArrayHasKey( 'proof-item', $foreign->stored['response'] );
			self::assertSame( array( $foreign, array( 'response' ), 'plugin' === $type ? 5 : 3, 2 ), array( $filter( $foreign ), $foreign->writes, $foreign->reads, $foreign->isset_calls ) );

			foreach ( array( null, false ) as $malformed ) {
				$invalid              = clone $foreign;
				$invalid->stored      = array( 'response' => $malformed );
				$invalid->writes      = array();
				$invalid->reads       = 0;
				$invalid->isset_calls = 0;
				self::assertSame( array( $invalid, array( 'response' ), ( 'plugin' === $type ? 2 : 1 ) + ( null === $malformed ? 0 : 1 ), 1 ), array( $filter( $invalid ), $invalid->writes, $invalid->reads, $invalid->isset_calls ) );
			}

			$plain = (object) array(
				'response' => array( 'retained' => 'keep' ),
				'other'    => 'untouched',
			);
			self::assertSame( array( $plain, 'keep', 'untouched' ), array( $filter( $plain ), $plain->response['retained'], $plain->other ) );
			self::assertInstanceOf( \stdClass::class, $filter( false ) );
		}
	}

	public function test_both_transient_fixtures_preserve_native_property_write_errors(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$foreign = new class() {
				public readonly mixed $response;
				public function __construct() {
					$this->response = null;
				}
			};
			$failure = self::assert_throws( \Error::class, fn () => $this->filter( $type )( $foreign ), 'A readonly foreign response must reject the existing write.' );
			self::assertStringContainsString( 'readonly property', $failure->getMessage() );
		}
	}

	/** @return Closure(mixed): object */
	private function filter( string $type ): Closure {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the two real transient callbacks without running the disposable installed-site proof.
		$source = file_get_contents( __DIR__ . '/core-updater-proof.php' );
		self::assertIsString( $source );
		$method = strpos( $source, 'private function update_' . $type . '(' );
		self::assertIsInt( $method );
		$start = strpos( $source, 'static function ( mixed $transient )', $method );
		self::assertIsInt( $start );
		$end = strpos( $source, "\n\t\t\t},", $start );
		self::assertIsInt( $end );
		$identifier           = 'proof-item';
		$slug                 = 'proof-item';
		$archive              = '/fixture/archive.zip';
		$version              = '2.0.0';
		$offer                = (object) array(
			'plugin'  => $identifier,
			'package' => $archive,
		);
		$unrelated_identifier = 'other/item.php';
		$unrelated_archive    = '/fixture/unrelated.zip';
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Execute only the actual isolated callbacks; no WordPress bootstrap, filesystem mutation or installed proof is invoked.
		$filter = eval( 'return ' . substr( $source, $start, $end - $start ) . "\n};" );
		self::assertInstanceOf( Closure::class, $filter );
		return $filter;
	}
}
