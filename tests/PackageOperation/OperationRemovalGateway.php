<?php
/**
 * Package removal gateway test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\PackageRemoval\PackageRemovalGateway;

final class OperationRemovalGateway implements PackageRemovalGateway {
	public function installed_targets( string $type ): array {
		return array( ( 'plugin' === $type ? 'example/example.php' : 'example' ) => 'Example' );
	}

	public function installed_fingerprint( string $type, string $identifier ): string {
		return hash( 'sha256', $type . '|' . $identifier );
	}

	/** @return \Closure(): bool */
	public function deletion_postcondition( string $type, string $identifier, bool $allow_absent = false ): \Closure {
		unset( $allow_absent, $type, $identifier );
		return static fn (): bool => true;
	}

	public function invalidate_native_target( string $type, string $identifier ): void {
		unset( $type, $identifier );
	}

	public function plugin_is_active( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function plugin_has_active_dependents( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function plugin_shares_directory( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function plugin_path_is_safe( string $identifier ): bool {
		unset( $identifier );
		return true;
	}

	public function deactivate_plugin( string $identifier ): void {
		unset( $identifier );
	}

	public function delete_plugin( string $identifier ): bool {
		unset( $identifier );
		return true;
	}

	public function theme_deletion_blocker( string $stylesheet ): ?string {
		unset( $stylesheet );
		return null;
	}

	public function theme_path_is_safe( string $stylesheet ): bool {
		unset( $stylesheet );
		return true;
	}

	public function delete_theme( string $stylesheet ): bool {
		unset( $stylesheet );
		return true;
	}
}
