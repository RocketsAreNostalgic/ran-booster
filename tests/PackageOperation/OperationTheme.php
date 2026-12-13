<?php
/**
 * Theme entity test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\Theme;

final class OperationTheme extends Theme {
	public function __construct( string $stylesheet = '' ) {
		$this->stylesheet = $stylesheet;
		$this->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		$this->name = 'Example';
	}
}
