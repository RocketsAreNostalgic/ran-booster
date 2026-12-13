<?php
/**
 * Minimal installed Plugin test double for prospective release verification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\Plugin;

final class ProspectiveInstalledPlugin extends Plugin {

	public function __construct( string $file = '', string $version = '' ) {
		$this->file    = $file;
		$this->name    = 'Example';
		$this->version = $version;
	}
}
