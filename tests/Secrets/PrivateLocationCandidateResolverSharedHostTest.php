<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test-only namespaced functions model metadata that cannot be created without root.
require_once __DIR__ . '/fixtures/shared-host-functions.php';

// Test fixtures deliberately exercise native filesystem semantics.

use PHPUnit\Framework\TestCase;
use RAN\Secrets\PrivateLocationCandidateResolver;

/**
 * Verifies shared-host ancestor ownership and HTTP/CLI parity for private secrets paths.
 */
final class PrivateLocationCandidateResolverSharedHostTest extends TestCase {

	private string $root;
	private string $temporary_boundary;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$suffix                   = bin2hex( random_bytes( 6 ) );
		$this->root               = sys_get_temp_dir() . '/ran-booster-shared-host-' . $suffix;
		$this->temporary_boundary = sys_get_temp_dir() . '/ran-booster-shared-host-temp-' . $suffix;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->root . '/account/site/public/wp-content/plugins/ran-booster', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->root . '/account/site/.git', 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->root . '/account/private/ran-booster', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->temporary_boundary, 0700 ) );
		$this->root = (string) realpath( $this->root );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_shared_host_stat'] );
		unset( $GLOBALS['ran_booster_shared_host_identity'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		chmod( $this->root, 0700 );
		$this->remove( $this->root );
		$this->remove( $this->temporary_boundary );
	}

	public function test_accepts_ahost_managed_group_writable_ancestor_outside_the_php_identity(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->root, 0770 ) );
		$groups = posix_getgroups();
		self::assertIsArray( $groups );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => max( array_merge( $groups, array( posix_getegid() ) ) ) + 10000,
		);

		$resolver  = new PrivateLocationCandidateResolver( $this->temporary_boundary );
		$wordpress = $this->root . '/account/site/public';
		$content   = $wordpress . '/wp-content';
		$plugin    = $content . '/plugins/ran-booster';
		$discarded = array();
		$candidate = $resolver->resolve( $wordpress, $content, $plugin, $wordpress, $discarded );

		self::assertIsString( $candidate );
		self::assertStringStartsWith( $this->root . '/account/.ran-booster/', $candidate );
		self::assertSame( array(), $discarded );
		self::assertTrue( $resolver->validate_configured( $candidate, $wordpress, $content, $plugin, $wordpress ) );
		self::assertTrue(
			$resolver->validate_configured(
				$this->root . '/account/private/ran-booster/ran-booster-store.json',
				$wordpress,
				$content,
				$plugin,
				$wordpress
			)
		);
	}

	public function test_rejects_ahost_ancestor_in_the_php_effective_group(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->root, 0770 ) );
		$effective_group                             = posix_getegid();
		$GLOBALS['ran_booster_shared_host_stat']     = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => $effective_group,
		);
		$GLOBALS['ran_booster_shared_host_identity'] = array(
			'uid'    => posix_geteuid(),
			'gid'    => $effective_group,
			'groups' => array(),
		);

		$discarded = array();
		self::assertNull( $this->resolve( $discarded ) );
		self::assertSame( 'php_accessible_group_writable_ancestor', $discarded[0]['code'] ?? null );
	}

	public function test_fails_closed_when_supplementary_groups_cannot_be_read(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->root, 0770 ) );
		$GLOBALS['ran_booster_shared_host_stat']     = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => posix_getegid() + 10000,
		);
		$GLOBALS['ran_booster_shared_host_identity'] = array(
			'uid'    => posix_geteuid(),
			'gid'    => posix_getegid(),
			'groups' => false,
		);

		$discarded = array();
		self::assertNull( $this->resolve( $discarded ) );
		self::assertSame( 'php_accessible_group_writable_ancestor', $discarded[0]['code'] ?? null );
	}

	public function test_operator_configured_path_is_deterministic_between_http_and_cli(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a shared-host /home ancestor with mode 0775 owned by the host control plane.
		self::assertTrue( chmod( $this->root, 0775 ) );
		$groups = posix_getgroups();
		self::assertIsArray( $groups );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => max( array_merge( $groups, array( posix_getegid() ) ) ) + 10000,
		);

		$doc_root  = $this->root . '/account/public_html';
		$wordpress = $doc_root . '/blog';
		$content   = $wordpress . '/wp-content';
		$plugin    = $content . '/plugins/ran-booster';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create subdirectory WordPress install under public_html.
		self::assertTrue( mkdir( $plugin, 0700, true ) );

		$resolver = new PrivateLocationCandidateResolver( $this->temporary_boundary );
		$sidecar  = $this->root . '/account/.ran-booster/' . str_repeat( 'a', 32 ) . '/ran-booster-store.json';

		// HTTP (DOCUMENT_ROOT present) and WP-CLI/cron (DOCUMENT_ROOT unset) must agree.
		self::assertTrue( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, $doc_root, true ) );
		self::assertTrue( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, null, true ) );
		self::assertTrue(
			$resolver->validate_configured(
				$this->root . '/account/private/ran-booster/ran-booster-store.json',
				$wordpress,
				$content,
				$plugin,
				null,
				true
			)
		);

		// When the 0775 ancestor belongs to PHP's effective group, both HTTP and CLI reject it.
		$effective_group                             = posix_getegid();
		$GLOBALS['ran_booster_shared_host_stat']     = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => $effective_group,
		);
		$GLOBALS['ran_booster_shared_host_identity'] = array(
			'uid'    => posix_geteuid(),
			'gid'    => $effective_group,
			'groups' => array(),
		);

		self::assertFalse( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, $doc_root, true ) );
		self::assertFalse( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, null, true ) );
	}

	public function test_automatic_configured_path_is_deterministic_between_http_and_cli(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a shared-host /home ancestor with mode 0775 owned by the host control plane.
		self::assertTrue( chmod( $this->root, 0775 ) );
		$groups = posix_getgroups();
		self::assertIsArray( $groups );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => max( array_merge( $groups, array( posix_getegid() ) ) ) + 10000,
		);

		$doc_root  = $this->root . '/account/public_html';
		$wordpress = $doc_root . '/blog';
		$content   = $wordpress . '/wp-content';
		$plugin    = $content . '/plugins/ran-booster';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create subdirectory WordPress install under public_html.
		self::assertTrue( mkdir( $plugin, 0700, true ) );

		$resolver      = new PrivateLocationCandidateResolver( $this->temporary_boundary );
		$sidecar       = $this->root . '/account/.ran-booster/' . str_repeat( 'a', 32 ) . '/ran-booster-store.json';
		$public_inside = $doc_root . '/.ran-booster/' . str_repeat( 'b', 32 ) . '/ran-booster-store.json';

		// HTTP (DOCUMENT_ROOT present) and WP-CLI/cron (DOCUMENT_ROOT unset/empty) agree for verified automatic paths.
		self::assertTrue( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, $doc_root, false, true ) );
		self::assertTrue( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, null, false, true ) );
		self::assertTrue( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, '', false, true ) );
		self::assertFalse( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, null ) );

		// A path inside public_html remains rejected even when DOCUMENT_ROOT is absent.
		self::assertFalse( $resolver->validate_configured( $public_inside, $wordpress, $content, $plugin, $doc_root, false, true ) );
		self::assertFalse( $resolver->validate_configured( $public_inside, $wordpress, $content, $plugin, null, false, true ) );

		// When the 0775 ancestor belongs to PHP's effective group, both HTTP and CLI reject it.
		$effective_group                             = posix_getegid();
		$GLOBALS['ran_booster_shared_host_stat']     = array(
			'path' => $this->root,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => $effective_group,
		);
		$GLOBALS['ran_booster_shared_host_identity'] = array(
			'uid'    => posix_geteuid(),
			'gid'    => $effective_group,
			'groups' => array(),
		);

		self::assertFalse( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, $doc_root, false, true ) );
		self::assertFalse( $resolver->validate_configured( $sidecar, $wordpress, $content, $plugin, null, false, true ) );
	}

		/** @param list<array{directory:string,code:string,reason:string,component:string|null}> $discarded */
	private function resolve( array &$discarded ): ?string {
		$wordpress = $this->root . '/account/site/public';

		return ( new PrivateLocationCandidateResolver( $this->temporary_boundary ) )->resolve(
			$wordpress,
			$wordpress . '/wp-content',
			$wordpress . '/wp-content/plugins/ran-booster',
			$wordpress,
			$discarded
		);
	}

	private function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $path );
	}
}
