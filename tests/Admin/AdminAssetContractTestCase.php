<?php
/**
 * Shared local asset and view reader harness for admin stylesheet and markup contract tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Booster;

/**
 * Provides local asset, stylesheet component, and view source helpers shared across admin asset contract tests.
 */
abstract class AdminAssetContractTestCase extends TestCase {

	protected function asset( string $file ): string {
		if ( 'ran-booster.css' !== $file ) {
			return $this->raw_asset( $file );
		}

		$all = glob( dirname( __DIR__, 2 ) . '/assets/ran-booster/*.css' );
		self::assertIsArray( $all );
		$ordered = array_values( array_unique( array_merge( $this->style_components(), array_map( 'basename', $all ) ) ) );

		return implode(
			"\n",
			array_map(
				fn ( string $component ): string => $this->raw_asset( 'ran-booster/' . $component ),
				$ordered
			)
		);
	}

	protected function raw_asset( string $file ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Tests inspect local source assets without HTTP.
		$contents = file_get_contents( dirname( __DIR__, 2 ) . '/assets/' . $file );

		self::assertIsString( $contents );

		return $contents;
	}

	/** @return list<string> */
	protected function style_components(): array {
		$constant = ( new \ReflectionClass( Booster::class ) )->getReflectionConstant( 'ADMIN_STYLE_COMPONENTS' );
		self::assertNotFalse( $constant );
		$component_list = $constant->getValue();

		self::assertIsArray( $component_list );

		if ( ! array_is_list( $component_list ) ) {
			self::fail( 'Style components must be a list.' );
		}
		foreach ( $component_list as $component ) {
			self::assertIsString( $component );
		}
		return $component_list;
	}

	protected function view( string $file ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Tests inspect local view source without HTTP.
		$contents = file_get_contents( dirname( __DIR__, 2 ) . '/views/' . $file );

		self::assertIsString( $contents );

		return $contents;
	}

	protected function source( string $file ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Tests inspect local source without HTTP.
		$contents = file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );

		self::assertIsString( $contents );

		return $contents;
	}

	protected function read_path( string $absolute_path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
		return (string) file_get_contents( $absolute_path );
	}
}
