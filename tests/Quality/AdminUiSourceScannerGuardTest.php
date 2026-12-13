<?php
/**
 * Prevents new tests/Admin/ files from introducing views/ or assets/ UI source scanners.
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
 * Enforces a narrow explicit allowlist of legacy tests/Admin/ files that read
 * views/ or assets/ sources via PHP file-reading APIs (file_get_contents, file,
 * readfile, fopen, SplFileObject). Prune entries as #1047 retires legacy
 * source-text checks in favour of live browser journeys and behavioural tests.
 */
final class AdminUiSourceScannerGuardTest extends TestCase {
	/**
	 * Frozen legacy allowlist of tests/Admin/ PHP files that read views/ or
	 * assets/ source files. Disposable sidecar/ZIP fixture readers are excluded
	 * automatically by AST scoping.
	 */
	private const LEGACY_ADMIN_UI_SOURCE_SCANNERS = array(
		'tests/Admin/AdminAssetContractTest.php',
		'tests/Admin/AdminIndexViewTest.php',
		'tests/Admin/DocumentationViewTest.php',
		'tests/Admin/ExternalLinkMarkerTest.php',
		'tests/Admin/Feedback/FeedbackFlashTest.php',
		'tests/Admin/HtmxRequestTimeoutContractTest.php',
		'tests/Admin/InstallSubfolderValidationTest.php',
		'tests/Admin/InvalidFieldBorderContractTest.php',
		'tests/Admin/ManagementHistoryDetailsTest.php',
		'tests/Admin/NonceFieldTest.php',
		'tests/Admin/OnboardingViewTest.php',
		'tests/Admin/PackageBusyLabelContractTest.php',
		'tests/Admin/PackageControlContractTest.php',
		'tests/Admin/PackageIndexNoticePlacementTest.php',
		'tests/Admin/PopoverTest.php',
		'tests/Admin/PortabilityMigrationHooksTest.php',
		'tests/Admin/ReleaseManagement/ReleaseManagementControlsTest.php',
		'tests/Admin/ReleaseManagement/ReleaseManagementProspectiveAdministrationTest.php',
		'tests/Admin/RepeatPackageViewTest.php',
		'tests/Admin/SettingsPageTest.php',
		'tests/Admin/StatusToneVocabularyTest.php',
	);

	private ?Parser $parser = null;

	public function test_admin_ui_source_scanners_stay_within_narrow_legacy_allowlist(): void {
		$root     = dirname( __DIR__, 2 );
		$actual   = array();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/tests/Admin', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned test PHP AST for the UI source-scanner guard.
			$source = file_get_contents( $file->getPathname() );
			self::assertIsString( $source, 'Unable to read ' . $relative );
			$nodes = $this->parse_resolved_ast( $source, $relative );
			if ( $this->scans_ui_sources( $nodes ) ) {
				$actual[] = $relative;
			}
		}

		sort( $actual );
		$actual     = array_values( array_unique( $actual ) );
		$unexpected = array_values( array_diff( $actual, self::LEGACY_ADMIN_UI_SOURCE_SCANNERS ) );
		$stale      = array_values( array_diff( self::LEGACY_ADMIN_UI_SOURCE_SCANNERS, $actual ) );

		self::assertSame(
			array(),
			$unexpected,
			'New tests/Admin/ files must not scrape views/ or assets/ via file_get_contents()/file()/readfile()/fopen()/SplFileObject; cover rendered UI in Playwright journeys (#1046) or behavioural tests instead (#1047).'
		);
		self::assertSame(
			array(),
			$stale,
			'LEGACY_ADMIN_UI_SOURCE_SCANNERS has stale entries that no longer scan views/ or assets/; prune them from AdminUiSourceScannerGuardTest.'
		);
	}

	public function test_detector_catches_direct_aliased_alternative_and_helper_ui_scanners_without_flagging_fixtures(): void {
		$direct_view_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nfinal class ProbeTest {\n\tpublic function test_view(): void {\n\t\t\$html = file_get_contents( dirname( __DIR__, 2 ) . '/views/settings.php' );\n\t}\n}\n",
			'direct-view-read.php'
		);
		self::assertTrue( $this->scans_ui_sources( $direct_view_read ) );

		$aliased_asset_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nuse function file_get_contents as slurp;\nfinal class ProbeTest {\n\tpublic function test_css(): void {\n\t\t\$css = slurp( dirname( __DIR__, 2 ) . '/assets/ran-booster.css' );\n\t}\n}\n",
			'aliased-asset-read.php'
		);
		self::assertTrue( $this->scans_ui_sources( $aliased_asset_read ) );

		$file_lines_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nfinal class ProbeTest {\n\tpublic function test_lines(): void {\n\t\t\$lines = file( dirname( __DIR__, 2 ) . '/views/base.php' );\n\t}\n}\n",
			'file-lines-read.php'
		);
		self::assertTrue( $this->scans_ui_sources( $file_lines_read ) );

		$spl_file_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nfinal class ProbeTest {\n\tpublic function test_spl(): void {\n\t\t\$reader = new \\SplFileObject( dirname( __DIR__, 2 ) . '/assets/ran-booster-dialog.js' );\n\t}\n}\n",
			'spl-file-read.php'
		);
		self::assertTrue( $this->scans_ui_sources( $spl_file_read ) );

		$helper_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nfinal class ProbeTest {\n\tpublic function test_helper(): void {\n\t\t\$css = \$this->read_source( 'assets/ran-booster.css' );\n\t}\n\tprivate function read_source( string \$path ): string {\n\t\treturn (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . \$path );\n\t}\n}\n",
			'helper-read.php'
		);
		self::assertTrue( $this->scans_ui_sources( $helper_read ) );

		$top_level_helper_read = $this->parse_resolved_ast(
			"<?php\n\$css = file_get_contents( dirname( __DIR__, 2 ) . '/assets/ran-booster.css' );\n",
			'top-level-helper-read.php'
		);
		self::assertTrue( $this->scans_ui_sources( $top_level_helper_read ) );

		$sidecar_and_view_render = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nfinal class ProbeTest {\n\tpublic function test_sidecar(): void {\n\t\trequire dirname( __DIR__, 2 ) . '/views/settings.php';\n\t\t\$bytes = file_get_contents( \$this->temp_sidecar_path );\n\t}\n}\n",
			'sidecar-and-view-render.php'
		);
		self::assertFalse( $this->scans_ui_sources( $sidecar_and_view_render ) );

		$zip_fixture_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nfinal class ProbeTest {\n\tpublic function test_zip(): void {\n\t\t\$zip->addFromString( 'example/assets/data.txt', 'hello' );\n\t\t\$bytes = file_get_contents( \$this->zip_path );\n\t}\n}\n",
			'zip-fixture-read.php'
		);
		self::assertFalse( $this->scans_ui_sources( $zip_fixture_read ) );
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
	 */
	private function scans_ui_sources( array $nodes ): bool {
		$finder        = new NodeFinder();
		$scopes        = $finder->find(
			$nodes,
			static fn ( Node $node ): bool => $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_
		);
		$helper_names  = array();
		$methods_by_id = array();

		// Check top-level statements outside classes/functions (e.g. helper files).
		$top_level = array();
		foreach ( $nodes as $node ) {
			if ( ! $node instanceof Node\Stmt\ClassLike && ! $node instanceof Node\Stmt\Function_ ) {
				$top_level[] = $node;
			}
		}
		if ( $this->scope_reads_ui_source( $top_level ) ) {
			return true;
		}

		foreach ( $scopes as $scope ) {
			if ( $scope instanceof Node\Stmt\ClassMethod ) {
				$methods_by_id[ strtolower( $scope->name->toString() ) ] = $scope;
			}

			$stmts = $scope->stmts ?? array();
			$reads = $this->find_file_reads( $stmts );
			if ( array() === $reads ) {
				continue;
			}

			if ( $this->has_ui_path_in_non_assert_nodes( $stmts ) || $this->has_ui_path_in_non_assert_nodes( $reads ) ) {
				return true;
			}

			if ( $scope instanceof Node\Stmt\ClassMethod && $this->method_reads_from_parameter( $scope, $reads ) ) {
				$helper_names[ strtolower( $scope->name->toString() ) ] = true;
			}
		}

		if ( array() === $helper_names ) {
			return false;
		}

		foreach ( $scopes as $scope ) {
			$stmts = $scope->stmts ?? array();
			if ( ! $this->calls_named_method( $stmts, $helper_names ) ) {
				continue;
			}
			if ( $this->has_ui_path_in_non_assert_nodes( $stmts ) ) {
				return true;
			}
			if ( $scope instanceof Node\Stmt\ClassMethod && $this->data_provider_has_ui_path( $scope, $methods_by_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<Node> $stmts
	 */
	private function scope_reads_ui_source( array $stmts ): bool {
		$reads = $this->find_file_reads( $stmts );
		if ( array() === $reads ) {
			return false;
		}

		return $this->has_ui_path_in_non_assert_nodes( $stmts ) || $this->has_ui_path_in_non_assert_nodes( $reads );
	}

	/**
	 * @param array<Node> $stmts
	 * @return list<Node>
	 */
	private function find_file_reads( array $stmts ): array {
		$finder = new NodeFinder();
		return array_values(
			$finder->find(
				$stmts,
				static function ( Node $node ): bool {
					if ( $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name ) {
						return in_array( strtolower( $node->name->toString() ), array( 'file_get_contents', 'file', 'readfile', 'fopen' ), true );
					}
					if ( $node instanceof Node\Expr\New_ && $node->class instanceof Node\Name ) {
						return 'splfileobject' === strtolower( ltrim( $node->class->toString(), '\\' ) );
					}
					return false;
				}
			)
		);
	}

	/**
	 * @param list<Node> $reads
	 */
	private function method_reads_from_parameter( Node\Stmt\ClassMethod $method, array $reads ): bool {
		$param_names = array();
		foreach ( $method->params as $param ) {
			if ( $param->var instanceof Node\Expr\Variable && is_string( $param->var->name ) ) {
				$param_names[ $param->var->name ] = true;
			}
		}
		if ( array() === $param_names ) {
			return false;
		}

		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$reads,
			static fn ( Node $node ): bool => $node instanceof Node\Expr\Variable
				&& is_string( $node->name )
				&& isset( $param_names[ $node->name ] )
		);
	}

	/**
	 * @param array<Node>          $stmts
	 * @param array<string, true>  $method_names
	 */
	private function calls_named_method( array $stmts, array $method_names ): bool {
		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$stmts,
			static fn ( Node $node ): bool => ( $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall )
				&& $node->name instanceof Node\Identifier
				&& isset( $method_names[ strtolower( $node->name->toString() ) ] )
		);
	}

	/**
	 * @param array<string, Node\Stmt\ClassMethod> $methods_by_id
	 */
	private function data_provider_has_ui_path( Node\Stmt\ClassMethod $method, array $methods_by_id ): bool {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PhpParser owns the ClassMethod::$attrGroups property.
		foreach ( $method->attrGroups as $group ) {
			foreach ( $group->attrs as $attr ) {
				if ( ! str_ends_with( strtolower( $attr->name->toString() ), 'dataprovider' ) ) {
					continue;
				}
				if ( ! isset( $attr->args[0] ) || ! $attr->args[0]->value instanceof Node\Scalar\String_ ) {
					continue;
				}
				$provider = $methods_by_id[ strtolower( $attr->args[0]->value->value ) ] ?? null;
				if ( null !== $provider && $this->has_ui_path_in_non_assert_nodes( $provider->stmts ?? array() ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function has_ui_path_in_non_assert_nodes( array $nodes ): bool {
		foreach ( $nodes as $node ) {
			if ( $this->node_contains_ui_path( $node ) ) {
				return true;
			}
		}

		return false;
	}

	private function node_contains_ui_path( Node $node ): bool {
		if ( $node instanceof Node\Expr\Include_ ) {
			return false;
		}
		if ( ( $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\MethodCall ) && $node->name instanceof Node\Identifier ) {
			$name = strtolower( $node->name->toString() );
			if ( str_starts_with( $name, 'assert' ) || 'addfromstring' === $name ) {
				return false;
			}
		}
		if ( $node instanceof Node\Scalar\String_ && $this->is_ui_source_path( $node->value ) ) {
			return true;
		}

		foreach ( $node->getSubNodeNames() as $sub_name ) {
			$sub = $node->$sub_name;
			if ( $sub instanceof Node && $this->node_contains_ui_path( $sub ) ) {
				return true;
			}
			if ( is_array( $sub ) ) {
				foreach ( $sub as $item ) {
					if ( $item instanceof Node && $this->node_contains_ui_path( $item ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	private function is_ui_source_path( string $value ): bool {
		if ( str_contains( $value, '://' ) || str_contains( $value, 'example/assets' ) ) {
			return false;
		}

		return 1 === preg_match( '~^(?:\.\.?/)?(?:/?views(?:/|$)|/?assets(?:/|$))|/(?:views|assets)(?:/|$)~', $value );
	}
}
