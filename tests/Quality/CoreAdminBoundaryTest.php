<?php
/**
 * Architecture guardrail enforcing the one-way Headless Core to Admin UI boundary (#1853).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Quality;

use PHPUnit\Framework\TestCase;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Enforces that Headless Core PHP files under RAN/ (excluding RAN/Admin/,
 * RAN/Dashboard.php, and RAN/Dispatcher.php) do not depend on Admin UI classes,
 * HTTP/redirect/nonce transport, or admin views/ templates outside an explicit,
 * minimal composition/teardown allowlist.
 */
final class CoreAdminBoundaryTest extends TestCase {

	/**
	 * Admin shell entrypoints at the RAN/ root excluded from Headless Core checks.
	 */
	private const ADMIN_SHELL_ROOT_FILES = array(
		'RAN/Dashboard.php',
		'RAN/Dispatcher.php',
	);

	/**
	 * Minimal justified allowlist of non-Admin RAN/ files permitted to reference
	 * RAN\Admin\*, RAN\Dashboard, or RAN\Dispatcher.
	 */
	private const ADMIN_REFERENCE_ALLOWLIST = array(
		'RAN/AddOn/ReleaseTracking/NativeProspectiveReleaseFacade.php',
		'RAN/AddOn/ReleaseTracking/NativeReleaseTrackingFacade.php',
		'RAN/Booster.php',
		'RAN/BoosterServiceProvider.php',
		'RAN/Troubleshooting/InstallationFacts.php',
		'RAN/Uninstall/LocalDataRemover.php',
	);

	/**
	 * Minimal justified allowlist of non-Admin RAN/ files permitted to read HTTP
	 * superglobals ($_POST, $_GET, $_REQUEST) or call redirect/AJAX/nonce helpers.
	 */
	private const HTTP_AND_NONCE_ALLOWLIST = array(
		'RAN/AddOn/Portability/NativePortabilityFacade.php',
		'RAN/AddOn/ReleaseTracking/NativeProspectiveReleaseFacade.php',
		'RAN/AddOn/ReleaseTracking/NativeReleaseTrackingFacade.php',
		'RAN/Booster.php',
		'RAN/BoosterServiceProvider.php',
		'RAN/WordPress/ManagedReleaseTargetRegistrar.php',
	);

	/**
	 * Minimal justified allowlist of non-Admin RAN/ files permitted to reference
	 * a path under views/.
	 */
	private const VIEWS_REFERENCE_ALLOWLIST = array(
		'RAN/Runtime/UnsupportedMultisiteBootstrap.php',
	);

	private const FORBIDDEN_SUPERGLOBALS = array(
		'_GET',
		'_POST',
		'_REQUEST',
	);

	private const FORBIDDEN_TRANSPORT_FUNCTIONS = array(
		'check_admin_referer',
		'check_ajax_referer',
		'wp_redirect',
		'wp_safe_redirect',
		'wp_send_json',
		'wp_send_json_error',
		'wp_send_json_success',
		'wp_verify_nonce',
	);

	private const VIEWS_PATH_PATTERN = '~(?:^|/)views(?:/|$)~';

	private ?Parser $parser = null;

	public function test_headless_core_does_not_reference_admin_or_shell_layers(): void {
		$actual = $this->matching_core_files(
			fn ( array $nodes ): bool => $this->references_admin_or_shell( $nodes )
		);

		$this->assert_boundary_matches(
			$actual,
			self::ADMIN_REFERENCE_ALLOWLIST,
			'Headless Core references to RAN\\Admin\\*, RAN\\Dashboard, or RAN\\Dispatcher'
		);
	}

	public function test_headless_core_does_not_access_http_redirect_or_nonce_transport(): void {
		$actual = $this->matching_core_files(
			fn ( array $nodes ): bool => $this->uses_http_redirect_or_nonce_transport( $nodes )
		);

		$this->assert_boundary_matches(
			$actual,
			self::HTTP_AND_NONCE_ALLOWLIST,
			'Headless Core HTTP superglobals, redirect, AJAX, or nonce transport'
		);
	}

	public function test_headless_core_does_not_reference_admin_views(): void {
		$actual = $this->matching_core_files(
			fn ( array $nodes ): bool => $this->references_views( $nodes )
		);

		$this->assert_boundary_matches(
			$actual,
			self::VIEWS_REFERENCE_ALLOWLIST,
			'Headless Core views/ template references'
		);
	}

	public function test_boundary_probes_detect_aliased_violations_without_false_positives(): void {
		$aliased_admin = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse RAN as Root;\nRoot\\Admin\\Foo::bar();\n",
			'aliased-admin-probe.php'
		);
		self::assertTrue( $this->references_admin_or_shell( $aliased_admin ) );

		$dashboard_import = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse RAN\\Dashboard;\n\$c = Dashboard::class;\n",
			'dashboard-probe.php'
		);
		self::assertTrue( $this->references_admin_or_shell( $dashboard_import ) );

		$dispatcher_fqn = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\n\$c = \\RAN\\Dispatcher::class;\n",
			'dispatcher-probe.php'
		);
		self::assertTrue( $this->references_admin_or_shell( $dispatcher_fqn ) );

		$string_service_lookup = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\n\$c = 'RAN\\\\Admin\\\\Foo';\n",
			'string-service-probe.php'
		);
		self::assertTrue( $this->references_admin_or_shell( $string_service_lookup ) );

		$provider_admin_namespace = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider;\nuse RAN\\RepositoryProvider\\Admin\\MetadataRules;\n\$c = MetadataRules::class;\n",
			'provider-admin-probe.php'
		);
		self::assertFalse( $this->references_admin_or_shell( $provider_admin_namespace ) );

		$aliased_non_admin = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse RAN\\{Storage\\Database as Admin};\n\$ref = Admin::class;\n",
			'non-admin-alias-probe.php'
		);
		self::assertFalse( $this->references_admin_or_shell( $aliased_non_admin ) );

		foreach ( array(
			'$x = $_POST["a"] ?? null;',
			'$x = $_GET["a"] ?? null;',
			'$x = $_REQUEST["a"] ?? null;',
			'wp_send_json_error( array() );',
			'wp_send_json_custom( array() );',
			'check_ajax_referer( "action" );',
			'wp_safe_redirect( "https://example.test" );',
			'wp_verify_nonce( "n", "a" );',
		) as $expr ) {
			$probe = $this->parse_resolved_ast(
				"<?php\nnamespace RAN\\Deployment;\n{$expr}\n",
				'transport-probe.php'
			);
			self::assertTrue( $this->uses_http_redirect_or_nonce_transport( $probe ), $expr );
		}

		$aliased_redirect = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse function wp_safe_redirect as redirect_now;\nredirect_now( 'https://example.test' );\n",
			'aliased-redirect-probe.php'
		);
		self::assertTrue( $this->uses_http_redirect_or_nonce_transport( $aliased_redirect ) );

		$namespaced_nonce = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse function RAN\\Deployment\\wp_verify_nonce;\nwp_verify_nonce( 'n', 'a' );\n",
			'namespaced-nonce-probe.php'
		);
		self::assertFalse( $this->uses_http_redirect_or_nonce_transport( $namespaced_nonce ) );

		$views_literal = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\n\$path = __DIR__ . '/../views/settings.php';\n",
			'views-probe.php'
		);
		self::assertTrue( $this->references_views( $views_literal ) );

		$non_views_literal = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\n\$label = 'reviews/summary';\n",
			'non-views-probe.php'
		);
		self::assertFalse( $this->references_views( $non_views_literal ) );
	}

	/**
	 * @param callable(array<Node>): bool $matcher
	 * @return list<string>
	 */
	private function matching_core_files( callable $matcher ): array {
		$root    = dirname( __DIR__, 2 );
		$matches = array();

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/RAN', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			if ( str_starts_with( $relative, 'RAN/Admin/' ) || in_array( $relative, self::ADMIN_SHELL_ROOT_FILES, true ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned PHP source AST for architecture boundary guardrails.
			$source = file_get_contents( $file->getPathname() );
			self::assertIsString( $source, 'Unable to read ' . $relative );
			$nodes = $this->parse_resolved_ast( $source, $relative );
			if ( $matcher( $nodes ) ) {
				$matches[] = $relative;
			}
		}

		sort( $matches );
		return array_values( array_unique( $matches ) );
	}

	/**
	 * @return array<Node>
	 */
	private function parse_resolved_ast( string $source, string $label ): array {
		if ( null === $this->parser ) {
			$this->parser = ( new ParserFactory() )->createForNewestSupportedVersion();
		}

		$nodes = $this->parser->parse( $source );
		self::assertIsArray( $nodes, 'Unable to parse ' . $label );

		return ( new NodeTraverser( new NameResolver() ) )->traverse( $nodes );
	}

	/**
	 * @param list<string> $actual
	 * @param list<string> $allowlist
	 */
	private function assert_boundary_matches( array $actual, array $allowlist, string $label ): void {
		$unexpected = array_values( array_diff( $actual, $allowlist ) );
		$stale      = array_values( array_diff( $allowlist, $actual ) );

		self::assertSame(
			array(),
			$unexpected,
			$label . ' must not leak into Headless Core (#1853).'
		);
		self::assertSame(
			array(),
			$stale,
			$label . ' allowlist has stale entries that no longer match; prune them from CoreAdminBoundaryTest.'
		);
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function references_admin_or_shell( array $nodes ): bool {
		foreach ( $this->imported_targets( $nodes ) as $target ) {
			if ( $this->is_forbidden_admin_symbol( $target ) ) {
				return true;
			}
		}

		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$nodes,
			fn ( Node $node ): bool => ( $node instanceof Node\Name\FullyQualified
				&& $this->is_forbidden_admin_symbol( $node->toString() ) )
				|| ( $node instanceof Node\Scalar\String_
					&& $this->is_forbidden_admin_symbol( $node->value ) )
		);
	}

	private function is_forbidden_admin_symbol( string $symbol ): bool {
		return 1 === preg_match( '/^RAN\\\\(?:Admin(?:\\\\|$)|Dashboard$|Dispatcher$)/i', ltrim( $symbol, '\\' ) );
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function uses_http_redirect_or_nonce_transport( array $nodes ): bool {
		$finder = new NodeFinder();

		return null !== $finder->findFirst(
			$nodes,
			static function ( Node $node ): bool {
				if ( $node instanceof Node\Expr\Variable
					&& is_string( $node->name )
					&& in_array( $node->name, self::FORBIDDEN_SUPERGLOBALS, true ) ) {
					return true;
				}
				if ( $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name ) {
					$resolved = strtolower( ltrim( $node->name->toString(), '\\' ) );
					if ( self::is_forbidden_transport_function( $resolved ) ) {
						return true;
					}
					// In a namespaced file, an unqualified global WP function call stays unqualified when no `use function` alias exists.
					if ( ! $node->name instanceof Node\Name\FullyQualified
						&& 1 === count( $node->name->getParts() )
						&& self::is_forbidden_transport_function( strtolower( $node->name->getLast() ) ) ) {
						return true;
					}
				}
				return false;
			}
		);
	}

	private static function is_forbidden_transport_function( string $name ): bool {
		return str_starts_with( $name, 'wp_send_json' )
			|| in_array( $name, self::FORBIDDEN_TRANSPORT_FUNCTIONS, true );
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function references_views( array $nodes ): bool {
		$finder = new NodeFinder();

		return null !== $finder->findFirst(
			$nodes,
			static fn ( Node $node ): bool => $node instanceof Node\Scalar\String_
				&& 1 === preg_match( self::VIEWS_PATH_PATTERN, $node->value )
		);
	}

	/**
	 * Collects resolved import targets from use and group-use statements (ignoring aliases).
	 *
	 * @param array<Node> $nodes
	 * @return list<string>
	 */
	private function imported_targets( array $nodes ): array {
		$finder  = new NodeFinder();
		$targets = array();

		foreach ( $finder->findInstanceOf( $nodes, Node\Stmt\Use_::class ) as $use_stmt ) {
			foreach ( $use_stmt->uses as $use ) {
				$targets[] = ltrim( $use->name->toString(), '\\' );
			}
		}

		foreach ( $finder->findInstanceOf( $nodes, Node\Stmt\GroupUse::class ) as $group_use ) {
			$prefix = ltrim( $group_use->prefix->toString(), '\\' );
			foreach ( $group_use->uses as $use ) {
				$targets[] = $prefix . '\\' . ltrim( $use->name->toString(), '\\' );
			}
		}

		return $targets;
	}
}
