<?php
/**
 * Architecture boundary tests ensuring RAN\RepositoryProvider\Support\* stays extraction-ready.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Verifies every class under RAN/RepositoryProvider/Support/ is concrete, trait-free,
 * reflection-free, and depends strictly on PHP stdlib, WordPress HTTP primitives, and
 * public RAN\RepositoryProvider\* contracts with zero Core-internal imports.
 */
final class SupportSdkBoundaryTest extends TestCase {

	private const EXPECTED_SUPPORT_FILES = array(
		'RAN/RepositoryProvider/Support/ArchivePreparationFlow.php',
		'RAN/RepositoryProvider/Support/BoundedHttpClient.php',
		'RAN/RepositoryProvider/Support/OperationRefused.php',
		'RAN/RepositoryProvider/Support/PaginatedBrowser.php',
		'RAN/RepositoryProvider/Support/StandardCredentialPolicy.php',
		'RAN/RepositoryProvider/Support/StandardWebhookPolicy.php',
		'RAN/RepositoryProvider/Support/StatelessWebhookLifecycleRunner.php',
	);

	private ?Parser $parser = null;

	public function test_support_sdk_ships_the_six_standalone_trait_free_helpers_without_core_internal_imports(): void {
		$root  = dirname( __DIR__, 3 );
		$files = $this->support_php_files( $root );

		self::assertSame( self::EXPECTED_SUPPORT_FILES, $files );

		$violations = array();
		foreach ( $files as $relative ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned PHP source AST for extraction-boundary enforcement.
			$source = file_get_contents( $root . '/' . $relative );
			self::assertIsString( $source, 'Unable to read ' . $relative );

			$nodes = $this->parse_resolved_ast( $source, $relative );
			foreach ( $this->find_violations( $nodes ) as $violation ) {
				$violations[] = $relative . ': ' . $violation;
			}
		}

		self::assertSame(
			array(),
			$violations,
			'RAN\\RepositoryProvider\\Support\\* must remain extraction-ready with zero Core-internal imports, traits, or reflection.'
		);
	}

	public function test_boundary_scanner_detects_core_internal_imports_traits_and_reflection(): void {
		$core_import = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\nuse RAN\\Secrets\\SecretsFile;\nfinal class Probe { public function f(): string { return SecretsFile::class; } }\n",
			'core-import-probe.php'
		);
		self::assertNotEmpty( $this->find_violations( $core_import ) );

		$aliased_core = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\nuse RAN as Root;\nfinal class Probe { public function f(): string { return Root\\Deployment\\PackageMutationGuard::class; } }\n",
			'aliased-core-probe.php'
		);
		self::assertNotEmpty( $this->find_violations( $aliased_core ) );

		$updater_support = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\nuse RAN\\UpdaterSupport\\V1\\FailureText;\nfinal class Probe { public function f(): string { return FailureText::class; } }\n",
			'updater-support-probe.php'
		);
		self::assertNotEmpty( $this->find_violations( $updater_support ) );

		$string_ref = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\nfinal class Probe { public const TARGET = 'RAN\\\\Storage\\\\Database'; }\n",
			'string-ref-probe.php'
		);
		self::assertNotEmpty( $this->find_violations( $string_ref ) );

		$trait_probe = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\ntrait HelperTrait {}\n",
			'trait-probe.php'
		);
		self::assertNotEmpty( $this->find_violations( $trait_probe ) );

		$reflection_probe = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\nfinal class Probe { public function f(): \\ReflectionClass { return new \\ReflectionClass( self::class ); } }\n",
			'reflection-probe.php'
		);
		self::assertNotEmpty( $this->find_violations( $reflection_probe ) );

		$allowed_probe = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\RepositoryProvider\\Support;\nuse RAN\\RepositoryProvider\\ProviderCode;\nuse RAN\\RepositoryProvider\\Admin\\CredentialKindMetadata;\nfinal class Probe { public function f( ProviderCode \$c, CredentialKindMetadata \$k ): string { return \$c->value . \$k->code; } }\n",
			'allowed-probe.php'
		);
		self::assertSame( array(), $this->find_violations( $allowed_probe ) );
	}

	/**
	 * @return list<string>
	 */
	private function support_php_files( string $root ): array {
		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root . '/RAN/RepositoryProvider/Support', FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( ! $file instanceof SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
				continue;
			}
			$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
		}

		sort( $files );

		return $files;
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
	 * @param array<Node> $nodes
	 * @return list<string>
	 */
	private function find_violations( array $nodes ): array {
		$finder     = new NodeFinder();
		$violations = array();

		foreach ( $this->imported_targets( $nodes ) as $target ) {
			if ( $this->is_forbidden_ran_symbol( $target ) ) {
				$violations[] = 'forbidden import ' . $target;
			}
		}

		foreach ( $finder->findInstanceOf( $nodes, Node\Stmt\Trait_::class ) as $trait ) {
			$violations[] = 'trait declaration ' . (string) $trait->name;
		}
		foreach ( $finder->findInstanceOf( $nodes, Node\Stmt\TraitUse::class ) as $trait_use ) {
			$violations[] = 'trait usage';
		}

		foreach ( $finder->findInstanceOf( $nodes, Node\Name\FullyQualified::class ) as $name ) {
			$symbol = ltrim( $name->toString(), '\\' );
			if ( $this->is_forbidden_ran_symbol( $symbol ) ) {
				$violations[] = 'forbidden symbol ' . $symbol;
			}
			if ( 1 === preg_match( '/\AReflection[A-Za-z0-9_]*\z/', $symbol ) ) {
				$violations[] = 'forbidden reflection ' . $symbol;
			}
		}

		foreach ( $finder->findInstanceOf( $nodes, Node\Expr\StaticCall::class ) as $call ) {
			if ( $call->class instanceof Node\Name\FullyQualified
				&& 'Closure' === ltrim( $call->class->toString(), '\\' )
				&& $call->name instanceof Node\Identifier
				&& 'bind' === strtolower( $call->name->toString() )
			) {
				$violations[] = 'forbidden Closure::bind';
			}
		}

		foreach ( $finder->findInstanceOf( $nodes, Node\Scalar\String_::class ) as $string ) {
			if ( $this->is_forbidden_ran_symbol( $string->value ) ) {
				$violations[] = 'forbidden string symbol ' . $string->value;
			}
		}

		return array_values( array_unique( $violations ) );
	}

	private function is_forbidden_ran_symbol( string $symbol ): bool {
		$trimmed = ltrim( $symbol, '\\' );
		if ( 1 !== preg_match( '/\ARAN\\\\/i', $trimmed ) ) {
			return false;
		}

		return 1 !== preg_match( '/\ARAN\\\\RepositoryProvider(?:\\\\|\z)/i', $trimmed );
	}

	/**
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
