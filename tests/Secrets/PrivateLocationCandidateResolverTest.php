<?php
/**
 * Private secrets location discovery and configured-path boundary tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test fixtures deliberately exercise native filesystem semantics.

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\PrivateLocationCandidateResolver;

/**
 * Verifies private secrets location discovery and configured-path boundary enforcement.
 */
final class PrivateLocationCandidateResolverTest extends TestCase {

	private string $root;
	private string $temporary_boundary;
	private string $wordpress;
	private string $content;
	private string $plugin;
	private PrivateLocationCandidateResolver $resolver;

	#[Before]
	protected function set_up_fixture(): void {
		$suffix                   = bin2hex( random_bytes( 6 ) );
		$this->root               = sys_get_temp_dir() . '/ran-booster-location-' . $suffix;
		$this->temporary_boundary = sys_get_temp_dir() . '/ran-booster-temporary-boundary-' . $suffix;
		$this->make_dir( $this->root . '/account/site/public/wp-content/plugins/ran-booster' );
		$this->make_dir( $this->root . '/account/site/.git' );
		$this->make_dir( $this->temporary_boundary );

		$resolved_root = realpath( $this->root );
		self::assertIsString( $resolved_root );
		$this->root      = $resolved_root;
		$this->wordpress = $this->root . '/account/site/public';
		$this->content   = $this->wordpress . '/wp-content';
		$this->plugin    = $this->content . '/plugins/ran-booster';
		$this->resolver  = new PrivateLocationCandidateResolver( $this->temporary_boundary );
	}

	#[After]
	protected function tear_down_fixture(): void {
		$this->remove( $this->root );
		$this->remove( $this->temporary_boundary );
	}

	public function test_suggests_randomized_128_bit_site_specific_path_outside_repository_and_web_roots(): void {
		$candidate  = $this->resolve_default();
		$second_run = $this->resolve_default();
		$pattern    = '#^' . preg_quote( $this->root . '/account', '#' ) . '/\.ran-booster/[a-f0-9]{32}/ran-booster-store\.json$#D';

		self::assertMatchesRegularExpression( $pattern, (string) $candidate );
		self::assertMatchesRegularExpression( $pattern, (string) $second_run );
		self::assertNotSame( $candidate, $second_run );
		self::assertTrue( $this->validate_default( (string) $candidate ) );
		// Existing configured legacy 16-hex-char paths remain valid.
		self::assertTrue( $this->validate_default( $this->root . '/account/.ran-booster/' . $this->fingerprint() . '/ran-booster-store.json' ) );
		self::assertDirectoryDoesNotExist( $this->root . '/account/.ran-booster' );
	}

	public function test_hosting_names_do_not_disqualify_operator_paths_and_do_not_authorize_automatic_paths(): void {
		$account = $this->root . '/var/www/vhosts/example';
		$legacy  = $account . '/.ran-booster/0123456789abcdef';
		$this->make_dir( $legacy );

		foreach ( array( 'httpdocs', 'Public_HTML', 'web', 'www/team/httpdocs' ) as $name ) {
			$site_root = $account . '/' . $name;
			$actual    = 'www/team/httpdocs' === $name ? $account . '/www' : $site_root;

			list( $wordpress, $content, $plugin ) = $this->make_site( $site_root . '/nested/blog' );

			foreach ( array( $actual, null, $wordpress ) as $document_root ) {
				self::assertTrue( $this->resolver->validate_configured( $legacy . '/ran-booster-store.json', $wordpress, $content, $plugin, $document_root, true ) );
				self::assertFalse( $this->resolver->validate_configured( $legacy . '/ran-booster-store.json', $wordpress, $content, $plugin, $document_root ) );
				self::assertFalse( $this->resolver->validate_configured( $wordpress . '/ran-booster-store.json', $wordpress, $content, $plugin, $document_root, true ) );
				self::assertNull( $this->resolver->resolve( $wordpress, $content, $plugin, $document_root ) );
			}

			self::assertFalse( $this->resolver->validate_configured( dirname( $wordpress ) . '/ran-booster-store.json', $wordpress, $content, $plugin, $actual, true ) );
		}
	}

	public function test_automatic_storage_requires_an_observed_root_without_a_wider_conflict(): void {
		$public = $this->root . '/account/httpdocs';

		list( $wordpress, $content, $plugin ) = $this->make_site( $public . '/nested/blog' );

		$candidate = $this->resolver->resolve( $wordpress, $content, $plugin, $public );
		self::assertIsString( $candidate );
		self::assertStringStartsWith( dirname( $public ) . '/.ran-booster/', $candidate );
		self::assertTrue( $this->resolver->validate_configured( $candidate, $wordpress, $content, $plugin, $public ) );
		self::assertFalse( $this->resolver->validate_configured( $candidate, $wordpress, $content, $plugin ) );
		foreach ( array( null, '' ) as $missing_root ) {
			self::assertTrue( $this->resolver->validate_configured( $candidate, $wordpress, $content, $plugin, $missing_root, false, true ) );
		}
		self::assertFalse( $this->resolver->validate_configured( $candidate, $wordpress, $content, $plugin, $content, false, true ) );
		self::assertFalse( $this->resolver->validate_configured( $public . '/.ran-booster/0123456789abcdef/ran-booster-store.json', $wordpress, $content, $plugin, null, false, true ) );
		foreach ( array( null, '', '   ', $wordpress, $content ) as $invalid_root ) {
			self::assertNull( $this->resolver->resolve( $wordpress, $content, $plugin, $invalid_root ) );
		}
	}

	public function test_configured_automatic_path_validates_without_document_root_while_rejecting_unsafe_boundaries(): void {
		$site    = $this->root . '/home/site';
		$public  = $site . '/public_html';
		$private = $site . '/.ran-booster/' . str_repeat( 'a', 32 );
		$valid   = $private . '/ran-booster-store.json';

		list( $wordpress, $content, $plugin ) = $this->make_site( $public . '/blog' );
		$this->make_dir( $private );
		$this->make_symlink( $private, $site . '/private-link' );

		// Unverified provenance still fails closed when DOCUMENT_ROOT is absent or empty.
		foreach ( array( null, '' ) as $missing_root ) {
			self::assertFalse( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, $missing_root ) );
		}

		// Verified automatic sibling validates under CLI/cron (null, empty, whitespace) and HTTP; initial provisioning still refuses without DOCUMENT_ROOT.
		foreach ( array( null, '', '   ' ) as $blank_root ) {
			self::assertTrue( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, $blank_root, false, true ) );
			self::assertNull( $this->resolver->resolve( $wordpress, $content, $plugin, $blank_root ) );
		}
		self::assertTrue( $this->resolver->validate_configured( $valid, $wordpress . '/', $content, $plugin, null, false, true ) );
		self::assertTrue( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, $public, false, true ) );

		// Unsafe and public paths remain rejected when DOCUMENT_ROOT is absent or empty.
		$unsafe_candidates = array(
			$public . '/.ran-booster/' . str_repeat( 'b', 32 ) . '/ran-booster-store.json',
			$wordpress . '/.ran-booster/' . str_repeat( 'c', 32 ) . '/ran-booster-store.json',
			$content . '/ran-booster-store.json',
			$plugin . '/ran-booster-store.json',
			$this->temporary_boundary . '/ran-booster-store.json',
			$site . '/.ran-booster/../.ran-booster/' . str_repeat( 'a', 32 ) . '/ran-booster-store.json',
			$site . '/private-link/ran-booster-store.json',
		);
		foreach ( $unsafe_candidates as $unsafe_candidate ) {
			self::assertFalse( $this->resolver->validate_configured( $unsafe_candidate, $wordpress, $content, $plugin, null, false, true ) );
			self::assertFalse( $this->resolver->validate_configured( $unsafe_candidate, $wordpress, $content, $plugin, '', false, true ) );
		}

		// Nested public/web/html layouts reject candidates inside the web root and accept private siblings under CLI/cron.
		foreach ( array( 'public', 'web', 'html' ) as $web_root_name ) {
			$nested_site    = $this->root . '/nested-' . $web_root_name;
			$nested_public  = $nested_site . '/' . $web_root_name;
			$nested_private = $nested_site . '/.ran-booster/' . str_repeat( 'd', 32 );

			list( $nested_wp, $nested_content, $nested_plugin ) = $this->make_site( $nested_public . '/wp' );
			$this->make_dir( $nested_private );

			self::assertFalse( $this->resolver->validate_configured( $nested_public . '/.ran-booster/' . str_repeat( 'e', 32 ) . '/ran-booster-store.json', $nested_wp, $nested_content, $nested_plugin, null, false, true ) );
			self::assertTrue( $this->resolver->validate_configured( $nested_private . '/ran-booster-store.json', $nested_wp, $nested_content, $nested_plugin, null, false, true ) );
		}

		// A separate VCS working copy containing the candidate itself is rejected without DOCUMENT_ROOT.
		$other_repo           = $site . '/other-repo';
		$other_repo_candidate = $other_repo . '/.ran-booster/' . str_repeat( 'f', 32 ) . '/ran-booster-store.json';
		$this->make_dir( $other_repo . '/.git' );
		$this->make_dir( dirname( $other_repo_candidate ) );
		self::assertFalse( $this->resolver->validate_configured( $other_repo_candidate, $wordpress, $content, $plugin, null, false, true ) );
		self::assertFalse( $this->resolver->validate_configured( $other_repo_candidate, $wordpress, $content, $plugin, null, true ) );

		// A relocated WP_PLUGIN_DIR outside ABSPATH and WP_CONTENT_DIR rejects candidates inside it without breaking resolve() or automatic_storage_base().
		$relocated_plugins = $site . '/custom-plugins';
		$inside_plugins    = $relocated_plugins . '/.ran-booster/' . str_repeat( '9', 32 ) . '/ran-booster-store.json';
		$this->make_dir( dirname( $inside_plugins ) );
		$resolved_with_sibling_plugins = $this->resolver->resolve( $wordpress, $content, $plugin, $public, $discarded, array( $relocated_plugins ) );
		self::assertIsString( $resolved_with_sibling_plugins );
		self::assertStringStartsWith( $site . '/.ran-booster/', $resolved_with_sibling_plugins );
		self::assertSame( $site . '/.ran-booster', $this->resolver->automatic_storage_base( $wordpress, $content, $plugin, $public, array( $relocated_plugins ) ) );
		self::assertFalse( $this->resolver->validate_configured( $inside_plugins, $wordpress, $content, $plugin, null, false, true, array( $relocated_plugins ) ) );
		self::assertFalse( $this->resolver->validate_configured( $inside_plugins, $wordpress, $content, $plugin, null, true, false, array( $relocated_plugins ) ) );
		self::assertTrue( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, null, false, true, array( $relocated_plugins ) ) );

		// Non-empty DOCUMENT_ROOT (HTTP) keeps strict containment and canonical-directory checks.
		self::assertFalse( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, $content, false, true ) );
		self::assertFalse( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, $site . '/missing-docroot', false, true ) );
		self::assertFalse( $this->resolver->validate_configured( $public . '/.ran-booster/0123456789abcdef/ran-booster-store.json', $wordpress, $content, $plugin, $public, false, true ) );

		// A VCS working-copy ancestor covering the site still invalidates the automatic path without DOCUMENT_ROOT.
		$this->make_dir( $site . '/.git' );
		foreach ( array( null, '' ) as $missing_root ) {
			self::assertFalse( $this->resolver->validate_configured( $valid, $wordpress, $content, $plugin, $missing_root, false, true ) );
		}
	}

	public function test_rejects_the_old_basename_as_a_configured_path_before_creating_directories(): void {
		self::assertFalse( $this->validate_default( $this->root . '/account/.ran-booster/' . $this->fingerprint() . '/secrets.json' ) );
		self::assertDirectoryDoesNotExist( $this->root . '/account/.ran-booster' );
	}

	public function test_never_suggests_apath_that_fails_the_configured_ancestor_policy(): void {
		$this->set_mode( $this->root . '/account', 0770 );
		$discarded = array();

		try {
			self::assertNull( $this->resolve_default( $discarded ) );
			self::assertCount( 1, $discarded );
			self::assertMatchesRegularExpression(
				'#^' . preg_quote( $this->root . '/account', '#' ) . '/\.ran-booster/[a-f0-9]{32}$#D',
				$discarded[0]['directory']
			);
			self::assertSame( 'broad_private_path_permissions', $discarded[0]['code'] );
			self::assertSame( 'A private path component is writable by its group or by other users.', $discarded[0]['reason'] );
			self::assertSame( $this->root . '/account', $discarded[0]['component'] );
		} finally {
			$this->set_mode( $this->root . '/account', 0700 );
		}
	}

	public function test_rejects_agroup_writable_ancestor_owned_by_php_even_when_owner_write_is_disabled(): void {
		$this->assert_root_mode_rejection( 0570, 'php_accessible_group_writable_ancestor' );
	}

	public function test_rejects_aworld_writable_host_ancestor(): void {
		$this->assert_root_mode_rejection( 0777, 'world_writable_host_ancestor' );
	}

	public function test_bazaar_working_copy_ancestor_is_a_boundary(): void {
		$private = $this->root . '/account/private';
		$this->make_dir( $private );
		self::assertTrue( $this->validate_default( $private . '/ran-booster-store.json' ) );

		$this->make_dir( $this->root . '/account/.bzr' );
		self::assertFalse( $this->validate_default( $private . '/ran-booster-store.json' ) );
	}

	public function test_rejects_unrelated_or_symlinked_boundaries(): void {
		self::assertIsString( $this->resolve_default() );

		$this->make_dir( $this->root . '/other' );
		self::assertNull( $this->resolver->resolve( $this->wordpress, $this->root . '/other', $this->plugin, $this->wordpress ) );

		$this->make_symlink( $this->wordpress, $this->root . '/public-link' );
		self::assertNull( $this->resolver->resolve( $this->root . '/public-link', $this->content, $this->plugin, $this->wordpress ) );
		self::assertNull( $this->resolver->resolve( $this->wordpress, $this->content, $this->plugin, $this->root . '/public-link' ) );
	}

	public function test_configured_path_must_remain_outside_unsafe_roots_and_have_no_symlinked_components(): void {
		$private = $this->root . '/account/private';
		$this->make_dir( $private );

		self::assertTrue( $this->validate_default( $private . '/ran-booster-store.json' ) );
		self::assertFalse( $this->validate_default( $this->content . '/ran-booster-store.json' ) );

		$this->set_mode( $private, 0770 );
		try {
			self::assertFalse( $this->validate_default( $private . '/ran-booster-store.json' ) );
		} finally {
			$this->set_mode( $private, 0700 );
		}

		$this->make_symlink( $private, $this->root . '/account/private-link' );
		self::assertFalse( $this->validate_default( $this->root . '/account/private-link/ran-booster-store.json' ) );
	}

	private function assert_root_mode_rejection( int $mode, string $expected_code ): void {
		$this->set_mode( $this->root, $mode );
		$discarded = array();

		try {
			self::assertNull( $this->resolve_default( $discarded ) );
			self::assertSame( $expected_code, $discarded[0]['code'] ?? null );
			self::assertSame( $this->root, $discarded[0]['component'] ?? null );
		} finally {
			$this->set_mode( $this->root, 0700 );
		}
	}

	/**
	 * @param array<array-key, mixed>|null                                                        $discarded
	 * @param-out list<array{directory:string,code:string,reason:string,component:string|null}> $discarded
	 */
	private function resolve_default( ?array &$discarded = null ): ?string {
		return $this->resolver->resolve( $this->wordpress, $this->content, $this->plugin, $this->wordpress, $discarded );
	}

	private function validate_default( string $candidate ): bool {
		return $this->resolver->validate_configured( $candidate, $this->wordpress, $this->content, $this->plugin, $this->wordpress );
	}

	/** @return array{0: string, 1: string, 2: string} */
	private function make_site( string $wordpress ): array {
		$content = $wordpress . '/wp-content';
		$plugin  = $content . '/plugins/ran-booster';
		$this->make_dir( $plugin );

		return array( $wordpress, $content, $plugin );
	}

	private function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $path, 0700, true ) );
	}

	private function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private function make_symlink( string $target, string $link ): void {
		self::assertTrue( symlink( $target, $link ) );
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

	private function fingerprint(): string {
		return substr( hash( 'sha256', implode( "\0", array( $this->wordpress, $this->content, $this->plugin ) ) ), 0, 16 );
	}
}
