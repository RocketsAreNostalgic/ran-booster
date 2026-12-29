<?php
/**
 * Quality guard tests for PHPStan production, selective Level 9, and development analysis coverage.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Quality;

use FilesystemIterator;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\DirectoryWalker;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileFinder;
use PHPStan\File\FileHelper;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Verifies PHPStan level-8 coverage, selective level-9 trust-boundary enforcement, profile guards, and runner isolation. */
final class ProductionAnalysisCoverageTest extends TestCase {

	private const XML_DECLARATION_PATTERN    = '~\A(?:\xEF\xBB\xBF)?<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"1\.[01]"|\'1\.[01]\')(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(?:"[A-Za-z][A-Za-z0-9._-]*"|\'[A-Za-z][A-Za-z0-9._-]*\'))?(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(?:"(?:yes|no)"|\'(?:yes|no)\'))?[ \t\r\n]*\?>~';
	private const SINGLE_PROCESS_LEVEL8_NEON = "parameters:\n\tlevel: 8\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n";

	/** @var list<string> */
	private array $temp_paths = array();

	#[After]
	protected function cleanup_temp_paths(): void {
		$paths            = array_reverse( $this->temp_paths );
		$this->temp_paths = array();
		foreach ( $paths as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				$this->remove_file( $path );
			} elseif ( is_dir( $path ) ) {
				$this->remove_tree( $path );
			}
		}
	}

	public function test_every_shipped_core_php_file_is_directly_analysed(): void {
		$shipped  = $this->shipped_php_files();
		$analysed = $this->analysed_files( $this->analysis_container() );

		self::assertNotEmpty( $shipped );
		self::assertSame( array(), array_values( array_diff( $shipped, $analysed ) ), 'Shipped PHP must be directly analysed, not merely scanned for symbols.' );
	}

	public function test_removing_template_or_asset_roots_exposes_missing_shipped_files(): void {
		$container = $this->analysis_container();
		$shipped   = $this->shipped_php_files();
		foreach ( array( 'views', 'assets' ) as $directory ) {
			$root     = $this->root() . '/' . $directory;
			$expected = array_values( array_filter( $shipped, static fn( string $file ): bool => str_starts_with( $file, $root . '/' ) ) );
			$missing  = array_values( array_diff( $shipped, $this->analysed_files_excluding( $container, array( $root . '/*' ) ) ) );

			self::assertNotEmpty( $expected );
			self::assertSame( $expected, $missing );
		}
	}

	public function test_an_excluded_shipped_file_fails_the_inventory_comparison(): void {
		$container = $this->analysis_container();
		$shipped   = $this->shipped_php_files();
		$analysed  = $this->analysed_files_excluding( $container, array( $shipped[0] ) );

		self::assertSame( array( $shipped[0] ), array_values( array_diff( $shipped, $analysed ) ) );
	}

	public function test_all_maintained_php_is_analysed_or_has_an_exact_historical_exemption(): void {
		$root       = $this->root();
		$exemptions = array(
			'tests/fixtures/provider-api11-registration/workflow-provider.php' => '3a8cc07fafbf8bd5fecc7cf74fee232cd8597be850bfacf052415fa56bb43658',
			'tests/fixtures/provider-api12-registration/repository-provider.php' => '3d4210d301badb765d1fcb041a931431eb8f7382c7fb91546e88560e570612d1',
		);
		foreach ( $exemptions as $path => $hash ) {
			self::assertSame( $hash, hash_file( 'sha256', $root . '/' . $path ), 'Deliberately unloadable historical fixtures require fresh review if their identity changes.' );
		}
		$expected = array_map( static fn( string $path ): string => $root . '/' . $path, array_keys( $exemptions ) );
		$actual   = array();
		foreach ( array( 'phpstan-development.neon', 'phpstan-integration.neon' ) as $profile ) {
			$files = $this->development_analysed_files( $root . '/' . $profile );
			self::assertSame( $expected, array_values( array_diff( $this->development_files( $root ), $files ) ), $profile );
			$actual = $files;
		}
		$selected = array();
		foreach ( $this->run_development_runner_json( $root, array( '--list' ) ) as $profile => $paths ) {
			self::assertContains( $profile, array( 'phpstan-development.neon', 'phpstan-integration.neon' ) );
			self::assertIsArray( $paths );
			foreach ( $paths as $path ) {
				self::assertIsString( $path );
				$isolated = 1 === preg_match( '~^' . preg_quote( $root, '~' ) . '/tests/(?:WordPress|fixtures|Integration)/~', $path );
				self::assertSame( $isolated ? 'phpstan-integration.neon' : 'phpstan-development.neon', $profile );
				$selected[] = $path;
			}
		}
		sort( $selected );
		self::assertSame( $actual, $selected );
		$production = $this->analysed_files( $this->analysis_container() );
		self::assertSame( array(), array_values( array_intersect( $production, $actual ) ) );
		self::assertSame( array(), array_values( array_diff( $this->root_php_files(), array_merge( $production, $actual, $expected ) ) ), 'New first-party roots must enter production or development analysis automatically.' );
	}

	public function test_local_and_ci_composer_graphs_preserve_complete_analysis_once(): void {
		$composer = $this->decode_json_array( $this->read_file( $this->root() . '/composer.json' ) );
		self::assertIsArray( $composer['scripts'] );
		$scripts = $composer['scripts'];
		$expand  = static function ( string $name ) use ( $scripts ): array {
			$pending  = array( '@' . $name );
			$expanded = array();
			$steps    = 0;
			while ( array() !== $pending ) {
				self::assertLessThan( 100, ++$steps, 'Composer aliases must terminate without cycles.' );
				$command = array_shift( $pending );
				$alias   = substr( $command, 1 );
				if ( str_starts_with( $command, '@' ) && isset( $scripts[ $alias ] ) ) {
					$pending = array_merge( (array) $scripts[ $alias ], $pending );
				} else {
					$expanded[] = $command;
				}
			}
			return $expanded;
		};
		self::assertSame(
			array( '@lint:syntax', '@i18n:fixture:check', '@admin-shell:check', '@standards', '@test:localisation-installed-safety', '@analyze:production', '@test' ),
			$scripts['check:common']
		);
		self::assertIsArray( $scripts['check'] );
		self::assertIsArray( $scripts['check:repository'] );
		self::assertSame( '@i18n:check', $scripts['check'][0] );
		self::assertSame( '@i18n:check', $scripts['check:repository'][0] );
		$analysis = array(
			'phpstan analyse --configuration=phpstan.neon --no-progress --memory-limit=2G -vv',
			'phpstan analyse --configuration=phpstan-level9.neon --no-progress --memory-limit=2G -vv',
			'Composer\\Config::disableProcessTimeout',
			'@php scripts/analyze-development.php',
		);
		self::assertSame( array_slice( $analysis, 0, 2 ), $expand( 'analyze:production' ) );
		self::assertSame( array_slice( $analysis, 1, 1 ), $expand( 'analyze:level9' ) );
		self::assertSame( array_slice( $analysis, 2 ), $expand( 'analyze:development' ) );
		self::assertSame( $analysis, $expand( 'analyze' ), 'Keep production first, timeout disabled before the complete development runner.' );
		self::assertSame( array_merge( $expand( 'i18n:check' ), $expand( 'check:common' ), $expand( 'analyze:development' ) ), $expand( 'check' ) );
		$workflow = $this->read_file( $this->root() . '/.github/workflows/quality.yml' );
		self::assertSame( 2, preg_match_all( '/^\s+run: composer (check:repository|analyze:development)$/m', $workflow, $matches ) );
		$ci = array();
		foreach ( $matches[1] as $command ) {
			$ci = array_merge( $ci, $expand( $command ) );
		}
		self::assertSame( $expand( 'check' ), $ci, 'The CI split must neither omit nor duplicate any local PHP command.' );
	}

	public function test_new_development_files_and_body_errors_enter_analysis_automatically(): void {
		$config  = "parameters:\n\tlevel: 8\n";
		$fixture = $this->create_runner_fixture(
			'ran-core-analysis',
			array( 'tests/Admin', 'tests/WordPress' ),
			array(
				'phpstan-development.neon' => $config,
				'phpstan-integration.neon' => $config,
				'analysis.neon'            => $config,
				'scripts/New.php'          => '<?php',
				'tests/NewRoot.php'        => '<?php',
				'tests/Admin/Split.php'    => '<?php',
				'tests/WordPress/New.php'  => '<?php',
			)
		);
		self::assertSame( $this->development_files( $fixture ), $this->development_analysed_files( $fixture . '/analysis.neon', false ) );
		$profiles = $this->run_development_runner_json( $fixture, array( '--list' ) );
		self::assertSame( array( $fixture . '/tests/WordPress/New.php' ), $profiles['phpstan-integration.neon'] );
		self::assertSame( array( $fixture . '/scripts/New.php', $fixture . '/scripts/analyze-development.php', $fixture . '/tests/Admin/Split.php', $fixture . '/tests/NewRoot.php' ), $profiles['phpstan-development.neon'] );
		list( $status, $output ) = $this->run_development_runner( $fixture, array() );
		self::assertSame( 0, $status, $output );

		$body_control = static fn( string $return_expr ): string => "<?php\nfunction ran_core_accepted(): int { return 'intentional'; } // @phpstan-ignore return.type (Synthetic negative control.)\nfunction ran_core_new(): int { return " . $return_expr . "; }\n";
		foreach ( array( 'tests/Admin/Split.php', 'tests/WordPress/New.php' ) as $relative ) {
			$path = $fixture . '/' . $relative;
			$this->write_file( $path, $body_control( "'invalid'" ) );
			list( $status, $output ) = $this->run_development_runner( $fixture, array() );
			self::assertSame( 1, $status, $output );
			self::assertStringContainsString( 'ran_core_new', $output );
			self::assertStringContainsString( 'return.type', $output );
			$this->write_file( $path, '<?php' );
		}

		$path = $fixture . '/tests/Admin/Split.php';
		$this->write_file( $path, $body_control( "'invalid'" ) );
		list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $path );
		$diagnostic                       = $this->format_process_output( $stdout, $stderr );
		self::assertSame( 1, $status, $diagnostic );
		self::assertStringContainsString( 'return.type', $stdout, $diagnostic );
		$this->write_file( $path, $body_control( '1' ) );
		list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $path );
		self::assertSame( 0, $status, $this->format_process_output( $stdout, $stderr ) );
		$this->write_file( $fixture . '/stub.neon', $config . "\tstubFiles:\n\t\t- tests/Admin/Split.php\n" );
		self::assertNotContains( $path, $this->development_analysed_files( $fixture . '/stub.neon', false ) );
		foreach ( array( 'tests/Admin/template.phtml', 'scripts/template-command' ) as $template_path ) {
			$template_path = $fixture . '/' . $template_path;
			$this->write_file( $template_path, str_repeat( '<p>Template</p>', 100 ) . '<?php echo 1;' );
			self::assertContains( $template_path, $this->development_files( $fixture ) );
			self::assertNotContains( $template_path, $this->development_analysed_files( $fixture . '/analysis.neon', false ) );
		}
		$short_path = $fixture . '/tests/Admin/short.tpl';
		foreach ( $this->short_tag_discovery_cases() as $source => $expected ) {
			$this->write_file( $short_path, $source );
			self::assertSame( $expected, in_array( $short_path, $this->development_files( $fixture ), true ), $source );
		}
	}

	public function test_batching_preserves_fixture_worlds_and_reports_new_body_errors(): void {
		$prefix  = "<?php\nnamespace RAN\\Tests;\n";
		$clean   = $prefix . 'class BatchCandidate { public function value( \Closure $cb ): int { $fn = static fn( int $v ): int => $v; return $fn( 1 ) + $cb( 1 ) + ( static fn( int $v ): int => $v )( 1 ); } }';
		$fixture = $this->create_runner_fixture(
			'ran-batch-analysis',
			array( 'tests/WordPress' ),
			array(
				'phpstan-development.neon'      => self::SINGLE_PROCESS_LEVEL8_NEON,
				'phpstan-integration.neon'      => self::SINGLE_PROCESS_LEVEL8_NEON,
				'tests/First.php'               => $prefix . 'class BatchFirst { public function value(): int { return 1; } }',
				'tests/Candidate.php'           => $clean,
				'tests/WordPress/Installed.php' => $prefix . 'class BatchInstalled { public function installed_error(): int { return 1; } }',
				'tests/WordPress/Sibling.php'   => $prefix . 'class BatchSibling { public static function value(): int { return 1; } }',
				'tests/WordPress/Consumer.php'  => $prefix . 'class BatchConsumer { public function read(): int { return BatchSibling::value(); } }',
			)
		);
		self::assertSame(
			array( $fixture . '/tests/Candidate.php', $fixture . '/tests/First.php' ),
			$this->run_development_runner_json( $fixture, array( '--list-batch' ) )
		);

		$isolated = array(
			'foreign class'                => '<?php namespace RAN; class BatchForeign {}',
			'function'                     => $prefix . 'function fixture_symbol(): int { return 1; } class BatchCandidate {}',
			'constant'                     => $prefix . 'const FIXTURE_VALUE = 1; class BatchCandidate {}',
			'define'                       => $prefix . "define('FIXTURE_VALUE', 1); class BatchCandidate {}",
			'qualified define'             => $prefix . "\\define('FIXTURE_VALUE', 1); class BatchCandidate {}",
			'aliased define'               => $prefix . "use function define as fixture_define; fixture_define('FIXTURE_VALUE', 1); class BatchCandidate {}",
			'class alias'                  => $prefix . "class_alias(BatchCandidate::class, 'ForeignAlias'); class BatchCandidate {}",
			'aliased class alias'          => $prefix . "use function class_alias as fixture_alias; fixture_alias(BatchCandidate::class, 'ForeignAlias'); class BatchCandidate {}",
			'dynamic call'                 => $prefix . '$callback = "define"; $callback("FIXTURE_VALUE", 1); class BatchCandidate {}',
			'method dynamic define'        => $prefix . 'class BatchCandidate { public function run(): void { $cb = "define"; $cb("FIXTURE_VALUE", 1); } }',
			'method indirect define'       => $prefix . 'class BatchCandidate { public function run(): void { $a = "define"; $b = $a; $b("FIXTURE_VALUE", 1); } }',
			'method helper callable'       => $prefix . 'class BatchCandidate { private function target(): string { return "define"; } public function run(): void { $cb = $this->target(); $cb("FIXTURE_VALUE", 1); } }',
			'method array callable'        => $prefix . 'class BatchCandidate { public function run(): void { $fns = array( "define" ); $fns[0]("FIXTURE_VALUE", 1); } }',
			'method literal array'         => $prefix . 'class BatchCandidate { public function run(): void { array( "define" )[0]("FIXTURE_VALUE", 1); } }',
			'method property call'         => $prefix . 'class BatchCandidate { private mixed $cb = "define"; public function run(): void { ($this->cb)("FIXTURE_VALUE", 1); } }',
			'method callable param'        => $prefix . 'class BatchCandidate { public function run( callable $cb ): void { $cb("FIXTURE_VALUE", 1); } }',
			'method by-ref arg'            => $prefix . 'class BatchCandidate { private function mutate( mixed &$x ): void { $x = "define"; } public function run(): void { $fn = static fn(): int => 1; $this->mutate( $fn ); $fn("FIXTURE_VALUE", 1); } }',
			'method array ref alias'       => $prefix . 'class BatchCandidate { public function run(): void { $fn = static fn(): int => 1; $alias = array( &$fn ); $alias[0] = "define"; $fn("FIXTURE_VALUE", 1); } }',
			'method param array ref alias' => $prefix . 'class BatchCandidate { public function run( \Closure $cb ): void { $alias = array( &$cb ); $alias[0] = "define"; $cb("FIXTURE_VALUE", 1); } }',
			'method include scope'         => $prefix . 'class BatchCandidate { public function run( \Closure $cb ): void { require __DIR__ . "/Other.php"; $cb("FIXTURE_VALUE", 1); } }',
			'method string call'           => $prefix . 'class BatchCandidate { public function run(): void { ("define")("FIXTURE_VALUE", 1); } }',
			'eval'                         => $prefix . 'eval("class ForeignAlias {}"); class BatchCandidate {}',
			'procedural file'              => $prefix . 'echo 1;',
			'conditional duplicate'        => $prefix . 'if (true) { class BatchFirst {} }',
			'case variant duplicate'       => $prefix . 'class BATCHFIRST {}',
			'same-file duplicate'          => $prefix . 'if (true) { class BatchCandidate {} } else { class BATCHCANDIDATE {} }',
			'syntax error'                 => $prefix . 'class BatchBroken { public function (',
			'duplicate use alias'          => $prefix . "use Foo\\Bar as DupAlias;\nuse Baz\\Qux as DupAlias;\nclass BatchCandidate {}",
		);
		foreach ( $isolated as $reason => $source ) {
			$this->write_file( $fixture . '/tests/Candidate.php', $source );
			$batch = $this->run_development_runner_json( $fixture, array( '--list-batch' ), $reason );
			self::assertNotContains( $fixture . '/tests/Candidate.php', $batch, $reason );
			if ( in_array( $reason, array( 'conditional duplicate', 'case variant duplicate' ), true ) ) {
				self::assertNotContains( $fixture . '/tests/First.php', $batch, $reason );
			}
		}
		$this->write_files(
			$fixture,
			array(
				'tests/Candidate.php'           => $clean,
				'tests/FunctionA.php'           => $prefix . 'function partition_symbol(): int { return 1; }',
				'tests/FunctionB.php'           => $prefix . 'function PARTITION_SYMBOL(): string { return "valid"; } function partition_consumer(): int { return PARTITION_SYMBOL(); }',
				'tests/Added.php'               => $prefix . 'class BatchAdded { public function body_error(): int { return "invalid"; } }',
				'tests/WordPress/Installed.php' => $prefix . 'class BatchInstalled { public function body_error(): int { return "invalid"; } }',
			)
		);
		// Serial mode covers all four real diagnostics (including isolated integration class.notFound); parallel workers are covered by the four-worker shards and two-worker passing run.
		list( $status, $output ) = $this->run_development_runner( $fixture, array(), 1 );
		self::assertSame( 1, $status, $output );
		foreach ( array( '1 processes;', 'BatchAdded::body_error()', 'BatchInstalled::body_error()', 'partition_consumer()', 'BatchSibling', 'class.notFound', 'return.type' ) as $needle ) {
			self::assertStringContainsString( $needle, $output );
		}
		// CI shards must be disjoint and complete, and each must fail on the errors of its own groups.
		$errors = array(
			'BatchAdded::body_error()'     => 0,
			'BatchInstalled::body_error()' => 0,
			'partition_consumer()'         => 0,
			'BatchSibling'                 => 0,
		);
		$counts = array();
		foreach ( array( '1/2', '2/2' ) as $shard ) {
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 4, $shard );
			self::assertStringContainsString( '4 processes;', $output );
			if ( 1 !== preg_match( '~shard ' . preg_quote( $shard, '~' ) . ': (\d+) of (\d+) groups~', $output, $matches ) ) {
				self::fail( 'Expected the shard group count: ' . $output );
			}
			$counts[] = array( (int) $matches[1], (int) $matches[2] );
			$found    = 0;
			foreach ( array_keys( $errors ) as $error ) {
				if ( str_contains( $output, $error ) ) {
					++$errors[ $error ];
					++$found;
				}
			}
			self::assertSame( $found > 0 ? 1 : 0, $status, $output );
		}
		self::assertSame( array( 1, 1, 1, 1 ), array_values( $errors ), 'Each body error must be reported by exactly one shard.' );
		self::assertSame( $counts[0][1], $counts[1][1] );
		self::assertSame( $counts[0][1], $counts[0][0] + $counts[1][0] );
		self::assertGreaterThan( 0, $counts[0][0] );
		self::assertGreaterThan( 0, $counts[1][0] );
		foreach ( array( '0/2', '3/2', '1', '1/0', '10/10', 'a/b', ' 1/2' ) as $shard ) {
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 4, $shard );
			self::assertSame( 2, $status, $shard . ': ' . $output );
			self::assertStringContainsString( 'PHPSTAN_DEVELOPMENT_SHARD must be N/M', $output );
		}
		$this->write_files(
			$fixture,
			array(
				'tests/FunctionB.php'           => $prefix . 'function PARTITION_SYMBOL(): string { return "valid"; } function partition_consumer(): string { return PARTITION_SYMBOL(); }',
				'tests/WordPress/Consumer.php'  => $prefix . 'class BatchConsumer { public function read(): int { return 1; } }',
				'tests/Added.php'               => $prefix . 'class BatchAdded { public function body_error(): int { return 1; } }',
				'tests/WordPress/Installed.php' => $prefix . 'class BatchInstalled { public function body_error(): int { return 1; } }',
			)
		);
		// Isolate TMPDIR (with paired percent signs to guard NEON escaping) and verify per-worker cache cleanup after completion.
		$worker_tmp = $fixture . '/runner-%odd%-tmp';
		$this->make_directory( $worker_tmp );
		list( $status, $output ) = $this->run_development_runner( $fixture, array(), 2, null, $worker_tmp );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( '2 processes;', $output );
		self::assertSame( array( '.', '..' ), scandir( $worker_tmp ), 'Isolated per-worker PHPStan tmpDirs must be removed on completion.' );
		// Duplicate use aliases throw during NameResolver traversal and must stay isolated for PHPStan to report cleanly instead of crashing the runner.
		$this->write_file( $fixture . '/tests/Candidate.php', $prefix . "use Foo\\Bar as DupAlias;\nuse Baz\\Qux as DupAlias;\nclass BatchCandidate {}" );
		list( $status, $output ) = $this->run_development_runner( $fixture, array(), 2, null, $worker_tmp );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( 'DupAlias', $output );
		self::assertSame( array( '.', '..' ), scandir( $worker_tmp ), 'Isolated per-worker PHPStan tmpDirs must be removed after a failing run.' );
		$this->write_file( $fixture . '/tests/Candidate.php', $clean );
		list( $status, $output ) = $this->run_development_runner( $fixture, array(), 0 );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'must be 1, 2 or 4', $output );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move only the private file to prove that profile ownership follows its current path.
		self::assertTrue( rename( $fixture . '/tests/Candidate.php', $fixture . '/tests/WordPress/Candidate.php' ) );
		self::assertSame(
			array( $fixture . '/tests/Added.php', $fixture . '/tests/First.php' ),
			$this->run_development_runner_json( $fixture, array( '--list-batch' ) )
		);
	}

	public function test_cross_profile_duplicate_class_names_keep_development_files_isolated(): void {
		$prefix  = "<?php\nnamespace RAN\\Tests;\n";
		$fixture = $this->create_runner_fixture(
			'ran-cross-profile-analysis',
			array( 'tests/WordPress', 'tests/fixtures', 'tests/Integration' ),
			array(
				'phpstan-development.neon'             => self::SINGLE_PROCESS_LEVEL8_NEON,
				'phpstan-integration.neon'             => self::SINGLE_PROCESS_LEVEL8_NEON,
				'tests/Unique.php'                     => $prefix . 'class BatchUnique { public function value(): int { return 1; } }',
				'tests/WordPressPeer.php'              => $prefix . 'class CrossProfileClass { public function value(): int { return 1; } }',
				'tests/FixturePeer.php'                => $prefix . 'interface CrossProfileInterface {}',
				'tests/IntegrationPeer.php'            => $prefix . 'trait CrossProfileTrait {}',
				'tests/WordPress/CollisionClass.php'   => $prefix . 'class CROSSPROFILECLASS { public function value(): string { return "conflict"; } }',
				'tests/fixtures/CollisionContract.php' => $prefix . 'interface crossprofileinterface {}',
				'tests/Integration/CollisionTrait.php' => $prefix . 'trait CROSSPROFILETRAIT {}',
				'tests/WordPress/SyntaxBroken.php'     => $prefix . 'class IntegrationBroken { public function (',
			)
		);
		// Cross-profile class, interface, and trait collisions must exclude the matching development files from the shared batch while keeping integration fixtures isolated.
		self::assertSame(
			array( $fixture . '/tests/Unique.php' ),
			$this->run_development_runner_json( $fixture, array( '--list-batch' ) ),
			'Development files sharing case-insensitive class-like names with integration fixtures must stay out of the shared batch.'
		);
		// Real analysis still runs every isolated file and propagates body errors cleanly.
		$this->remove_file( $fixture . '/tests/WordPress/SyntaxBroken.php' );
		$this->write_file( $fixture . '/tests/WordPressPeer.php', $prefix . 'class CrossProfileClass { public function value(): int { return "invalid"; } }' );
		list( $status, $output ) = $this->run_development_runner( $fixture, array(), 1 );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( 'CrossProfileClass::value()', $output );
		self::assertStringContainsString( 'return.type', $output );
		// Removing the colliding integration files lets the development files enter the batch cleanly.
		foreach ( array( 'tests/WordPress/CollisionClass.php', 'tests/fixtures/CollisionContract.php', 'tests/Integration/CollisionTrait.php' ) as $colliding ) {
			$this->remove_file( $fixture . '/' . $colliding );
		}
		self::assertSame(
			array( $fixture . '/tests/FixturePeer.php', $fixture . '/tests/IntegrationPeer.php', $fixture . '/tests/Unique.php', $fixture . '/tests/WordPressPeer.php' ),
			$this->run_development_runner_json( $fixture, array( '--list-batch' ) )
		);
	}

	public function test_a_future_extensionless_entrypoint_cannot_escape_analysis_coverage(): void {
		$root      = $this->create_temp_dir( 'ran-entrypoint', array( 'bin' ) );
		$container = $this->analysis_container();
		$this->write_file( $root . '/analysis.neon', "parameters:\n\tlevel: 8\n" );
		foreach ( array( 'new-command', 'template.phtml', 'template.PHTML', 'template.inc', 'template.html', 'template.htm', 'template.custom', 'template.tpl' ) as $name ) {
			$path = $root . '/bin/' . $name;
			foreach ( array( "#!/usr/bin/env php\n", "<main>Template</main>\n", str_repeat( '<p>Template</p>', 100 ) ) as $preamble ) {
				foreach ( array( '1', "'invalid'" ) as $value ) {
					$this->write_file( $path, $preamble . "<?php\nfunction ran_entrypoint_probe(): int { return " . $value . "; }\n" );
					$selected = $this->analysed_files( $container, array( $root . '/bin' ) );
					self::assertNotContains( $path, $selected );
					self::assertContains( $path, array_values( array_diff( $this->root_php_files( $root ), $selected ) ) );
				}
			}
			$this->remove_file( $path );
		}
		$template_path = $root . '/bin/template.custom';
		foreach ( $this->short_tag_discovery_cases() as $source => $expected ) {
			$this->write_file( $template_path, $source );
			self::assertSame( $expected, in_array( $template_path, $this->root_php_files( $root ), true ), $source );
			self::assertNotContains( $template_path, $this->analysed_files( $container, array( $root . '/bin' ) ) );
		}
		$this->remove_file( $template_path );
		$path = $root . '/bin/new-command';
		$this->write_file( $path, "<main>Template</main><?php function ran_entrypoint_probe(): int { return 'invalid'; }" );
		list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $root . '/analysis.neon', $path );
		$diagnostic                       = $this->format_process_output( $stdout, $stderr );
		self::assertSame( 1, $status, $diagnostic );
		self::assertStringContainsString( 'return.type', $stdout, $diagnostic );
	}

	/** @return array<string, array{string, string}> */
	public static function provide_production_profile_weakenings(): array {
		return array(
			'level seven'              => array( 'Production PHP requires at least level 8.', "\tlevel: 7\n" ),
			'ignoreErrors suppression' => array( 'Production analysis cannot hide diagnostics.', "\tignoreErrors:\n\t\t- '#unreviewed suppression#'\n" ),
			'shipped stubFile'         => array( '%ROOT%/RAN/Theme.php', "\tstubFiles:\n\t\t- %ROOT%/RAN/Theme.php\n" ),
		);
	}

	#[DataProvider( 'provide_production_profile_weakenings' )]
	public function test_production_profile_weakening_is_rejected_by_the_real_guard( string $expected, string $mutation ): void {
		$root = $this->root();
		$path = $this->write_inherited_profile( 'ran-production-profile', 'phpstan.neon', str_replace( '%ROOT%', $root, $mutation ) );
		$this->assert_guard_rejects( fn() => $this->analysis_container( $path ), str_replace( '%ROOT%', $root, $expected ), 'The production guard accepted a weakened effective configuration.' );
	}

	public function test_selective_level_nine_profile_covers_trust_boundaries_without_baselines(): void {
		$root      = $this->root();
		$expected  = array( $root . '/RAN/Secrets', $root . '/RAN/Webhook', $root . '/RAN/RepositoryProvider', $root . '/RAN/Portability' );
		$container = $this->analysis_container( $root . '/phpstan-level9.neon', 9 );
		self::assertTrue( $container->getParameter( 'checkExplicitMixed' ), 'Selective Level 9 must enforce explicit mixed checking.' );
		self::assertSame( $expected, $container->getParameter( 'paths' ), 'Selective Level 9 must target only the four reviewed trust boundaries.' );
		$analysed = $this->analysed_files( $container );
		$shipped  = array_values(
			array_filter(
				$this->shipped_php_files(),
				static function ( string $file ) use ( $expected ): bool {
					foreach ( $expected as $directory ) {
						if ( str_starts_with( $file, $directory . '/' ) ) {
							return true;
						}
					}
					return false;
				}
			)
		);
		self::assertNotEmpty( $shipped );
		self::assertSame( array(), array_values( array_diff( $shipped, $analysed ) ), 'Every shipped trust-boundary PHP file must enter the selective Level 9 pass.' );
		self::assertSame( 8, $this->analysis_container()->getParameter( 'level' ), 'Repository-wide production PHPStan floor remains at level 8.' );

		foreach ( array(
			'Production PHP requires at least level 9.'    => "\tlevel: 8\n",
			'Selective Level 9 requires checkExplicitMixed.' => "\tcheckExplicitMixed: false\n",
			'Production analysis cannot hide diagnostics.' => "\tignoreErrors:\n\t\t- '#unreviewed suppression#'\n",
		) as $expected_error => $mutation ) {
			$path = $this->write_inherited_profile( 'ran-level9-profile', 'phpstan-level9.neon', $mutation );
			$this->assert_guard_rejects( fn() => $this->analysis_container( $path, 9 ), $expected_error, 'The selective Level 9 guard accepted a weakened effective configuration.' );
		}
	}

	/** @return array<string, array{string}> */
	public static function provide_development_profiles(): array {
		return array(
			'development profile' => array( 'phpstan-development.neon' ),
			'integration profile' => array( 'phpstan-integration.neon' ),
		);
	}

	#[DataProvider( 'provide_development_profiles' )]
	public function test_development_profile_level_seven_is_rejected_by_the_real_guard( string $profile ): void {
		$path = $this->write_inherited_profile( 'ran-development-level', $profile, "\tlevel: 7\n" );
		$this->assert_guard_rejects( fn() => $this->development_analysed_files( $path ), 'Maintained development PHP requires at least level 8.', 'The development guard accepted level seven.' );
	}

	public function test_bootstrap_early_success_cannot_replace_analysis(): void {
		$fixture      = $this->create_temp_dir( 'ran-bootstrap' );
		$invalid_path = $fixture . '/invalid.php';
		$this->write_files(
			$fixture,
			array(
				'invalid.php' => '<?php function ran_bootstrap_probe( array $values ): void {}',
				'stop.php'    => '<?php exit( 0 );',
			)
		);
		foreach ( array(
			'phpstan.neon'             => 8,
			'phpstan-level9.neon'      => 9,
			'phpstan-development.neon' => null,
			'phpstan-integration.neon' => null,
		) as $profile => $production_level ) {
			$config = "includes:\n\t- " . $this->root() . '/' . $profile . "\n";
			$this->write_file( $fixture . '/analysis.neon', $config );
			list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $invalid_path );
			$diagnostic                       = $this->format_process_output( $stdout, $stderr );
			self::assertSame( 1, $status, $diagnostic );
			$json_start = strpos( $stdout, '{"totals"' );
			self::assertNotFalse( $json_start, $diagnostic );
			$report = $this->decode_json_array( explode( "\n", substr( $stdout, $json_start ) )[0] );
			self::assertIsArray( $report['files'] );
			self::assertIsArray( $report['files'][ $invalid_path ] );
			self::assertIsArray( $report['files'][ $invalid_path ]['messages'] );
			self::assertIsArray( $report['files'][ $invalid_path ]['messages'][0] );
			self::assertSame( 'missingType.iterableValue', $report['files'][ $invalid_path ]['messages'][0]['identifier'] );

			$this->write_file( $fixture . '/analysis.neon', $config . "parameters:\n\tbootstrapFiles:\n\t\t- " . $fixture . "/stop.php\n" );
			list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $invalid_path );
			$diagnostic                       = $this->format_process_output( $stdout, $stderr );
			self::assertSame( 0, $status, $diagnostic );
			self::assertSame( '', $stdout, $diagnostic );
			$this->assert_guard_rejects(
				fn() => null !== $production_level
					? $this->analysis_container( $fixture . '/analysis.neon', $production_level )
					: $this->development_analysed_files( $fixture . '/analysis.neon' ),
				'Analysis bootstrap execution requires exact reviewed identities.',
				'An unreviewed bootstrap replaced analysis with successful early exit.'
			);
		}
	}

	public function test_analyse_development_fixture_isolates_stdout_from_stderr(): void {
		$fixture = $this->create_temp_dir( 'ran-streams' );
		$warning = 'PHP Warning:  PHP Startup: simulated_module: Unable to initialize module';
		$this->write_files(
			$fixture,
			array(
				'target.php'      => '<?php function ran_stream_probe(): int { return 1; }',
				'stderr-stop.php' => "<?php fwrite( STDERR, \"{$warning}\\n\" ); exit( 0 );",
				'stdout-stop.php' => "<?php fwrite( STDERR, \"{$warning}\\n\" ); echo \"unexpected-stdout\\n\"; exit( 0 );",
			)
		);
		foreach ( array(
			'stderr-stop.php' => '',
			'stdout-stop.php' => 'unexpected-stdout',
		) as $bootstrap => $expected_stdout ) {
			$this->write_file( $fixture . '/analysis.neon', self::SINGLE_PROCESS_LEVEL8_NEON . "\tbootstrapFiles:\n\t\t- " . $fixture . '/' . $bootstrap . "\n" );
			list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $fixture . '/target.php' );
			$diagnostic                       = $this->format_process_output( $stdout, $stderr );
			self::assertSame( 0, $status, $diagnostic );
			if ( '' === $expected_stdout ) {
				self::assertSame( '', $stdout, $diagnostic );
			} else {
				self::assertStringContainsString( $expected_stdout, $stdout, $diagnostic );
				self::assertStringNotContainsString( $warning, $stdout, $diagnostic );
			}
			self::assertStringContainsString( $warning, $stderr );
		}
	}

	public function test_root_php_files_ignores_build_directory(): void {
		$fixture = $this->create_temp_dir( 'ran-build-exclusion', array( 'build/nested', 'src' ) );
		$this->write_files(
			$fixture,
			array(
				'src/tracked.php'         => '<?php function ran_build_exclusion_tracked(): int { return 1; }',
				'build/staged.php'        => '<?php function ran_build_exclusion_staged(): int { return 1; }',
				'build/nested/plugin.php' => '<?php function ran_build_exclusion_nested(): int { return 1; }',
				'build/ran-booster.zip'   => "PK\x03\x04<?php echo 1;",
			)
		);
		self::assertSame(
			array( str_replace( '\\', '/', $fixture ) . '/src/tracked.php' ),
			$this->root_php_files( $fixture ),
			'Local build/ artifacts must be ignored while PHP outside build/ remains discovered.'
		);
	}

	/** @return array<string, bool> */
	private function short_tag_discovery_cases(): array {
		return array(
			'<main>Template</main><? echo 7; ?>'        => true,
			"\xEF\xBB\xBF<? echo 7; ?>"                 => true,
			str_repeat( '<p>Template</p>', 100 ) . '<? echo 7; ?>' => true,
			'<?xmlfoo ?>'                               => true,
			'<?xml version="1.0"?><root/><? echo 7; ?>' => true,
			'<?xml version="1.0"?><root/>'              => false,
			"\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?><root/>" => false,
		);
	}

	/** @return list<string> */
	private function root_php_files( ?string $root = null ): array {
		$iterator = new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $root ?? $this->root(), FilesystemIterator::SKIP_DOTS ),
			static fn( SplFileInfo $file ): bool => ! in_array( $file->getFilename(), array( '.git', 'vendor', 'node_modules', 'ran-booster-workbench', '.phpunit.cache', '.plugin-check', 'coverage', 'build' ), true )
		);
		return $this->collect_php_files( new RecursiveIteratorIterator( $iterator ) );
	}

	/** @return list<string> */
	private function development_files( string $root ): array {
		$files = array();
		foreach ( array( 'scripts', 'tests' ) as $role ) {
			$files = array_merge( $files, $this->collect_php_files( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $role, FilesystemIterator::SKIP_DOTS ) ) ) );
		}
		sort( $files );
		return $files;
	}

	/**
	 * @param iterable<mixed> $entries
	 * @return list<string>
	 */
	private function collect_php_files( iterable $entries ): array {
		$files = array();
		foreach ( $entries as $file ) {
			if ( ! $file instanceof SplFileInfo || ! $file->isFile() ) {
				continue;
			}
			$extension = strtolower( $file->getExtension() );
			$header    = $this->read_file( $file->getPathname() );
			// Only actual data and declared shell fixtures retain embedded PHP examples.
			$json_data = 'json' === $extension && null !== json_decode( $header );
			$shell     = 'sh' === $extension && 1 === preg_match( '~\A#!(?:/usr/bin/env[ \t]+bash|/bin/bash)(?:[ \t][^\r\n]*)?\r?\n~', $header );
			$template  = 'md' !== $extension && ! $json_data && ! $shell;
			// Strip only a genuine leading XML declaration; later processing instructions remain visible.
			$header = preg_replace( self::XML_DECLARATION_PATTERN, '', $header ) ?? $header;
			if ( in_array( $extension, array( 'php', 'phtml' ), true ) || 1 === preg_match( $template ? '/<\?/' : '/\A(?:\xEF\xBB\xBF)?(?:#![^\r\n]*\R)?\s*<\?/', $header ) ) {
				$files[] = str_replace( '\\', '/', $file->getPathname() );
			}
		}
		sort( $files );
		return $files;
	}

	/**
	 * @param list<string> $arguments
	 * @return array{int, string}
	 */
	private function run_development_runner( string $root, array $arguments, ?int $workers = null, ?string $shard = null, ?string $tmpdir = null ): array {
		$environment = getenv();
		unset( $environment['PHPSTAN_DEVELOPMENT_SHARD'] );
		if ( null !== $workers ) {
			$environment['PHPSTAN_DEVELOPMENT_PROCESSES'] = (string) $workers;
		}
		if ( null !== $shard ) {
			$environment['PHPSTAN_DEVELOPMENT_SHARD'] = $shard;
		}
		if ( null !== $tmpdir ) {
			$environment['TMPDIR'] = $tmpdir;
		}
		list( $status, $stdout, $stderr ) = $this->run_php_process( array( PHP_BINARY, $root . '/scripts/analyze-development.php', ...$arguments ), $root, $environment );
		return array( $status, $stdout . $stderr );
	}

	/**
	 * @param list<string> $arguments
	 * @return array<int|string, mixed>
	 */
	private function run_development_runner_json( string $root, array $arguments, string $context = '' ): array {
		list( $status, $output ) = $this->run_development_runner( $root, $arguments );
		self::assertSame( 0, $status, '' !== $context ? $context . ': ' . $output : $output );
		return $this->decode_json_array( $output );
	}

	/** @return array{int, string, string} */
	private function analyse_development_fixture( string $config, string $file ): array {
		return $this->run_php_process(
			array( PHP_BINARY, $this->root() . '/vendor/bin/phpstan', 'analyse', '--configuration=' . $config, '--no-progress', '--error-format=json', $file ),
			dirname( $config )
		);
	}

	/**
	 * @param list<string>               $command
	 * @param array<string, string>|null $environment
	 * @return array{int, string, string}
	 */
	private function run_php_process( array $command, string $cwd, ?array $environment = null ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Invoke only the maintained local runner or locked analyzer against private fixtures.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$cwd,
			$environment
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		foreach ( array( $pipes[1], $pipes[2] ) as $pipe ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only the test-owned subprocess pipes.
			self::assertTrue( fclose( $pipe ) );
		}
		$status = proc_close( $process );
		self::assertIsString( $stdout );
		self::assertIsString( $stderr );
		return array( $status, $stdout, $stderr );
	}

	private function format_process_output( string $stdout, string $stderr ): string {
		return implode( "\n", array_filter( array( $stdout, $stderr ), static fn( string $part ): bool => '' !== $part ) );
	}

	/** @return list<string> */
	private function development_analysed_files( string $config, bool $wordpress = true ): array {
		$container = ( new ContainerFactory( $this->root() ) )->create( $this->root() . '/.phpunit.cache/development-coverage', array( $config ), array() );
		$this->assert_analysis_bootstraps( $container, $wordpress );
		$level = $container->getParameter( 'level' );
		self::assertTrue( 'max' === $level || (int) $level >= 8, 'Maintained development PHP requires at least level 8.' );
		self::assertSame( array(), $container->getParameter( 'ignoreErrors' ), 'Development analysis must not hide diagnostics.' );
		self::assertSame( array(), $container->getParameter( 'paths' ), 'Only the runner may select the per-file analysis target.' );
		$files = $this->analysed_files( $container, array( dirname( $config ) . '/scripts', dirname( $config ) . '/tests' ) );
		// @phpstan-ignore phpstanApi.constructor (Match the locked analyzer's stub exclusion semantics in the coverage guard.)
		$stubs = new FileExcluder( $container->getByType( FileHelper::class ), $container->getParameter( 'stubFiles' ) );
		// @phpstan-ignore phpstanApi.method (Use actual locked stub matching so analyzed coverage cannot count symbol-only files.)
		$files = array_values( array_filter( $files, static fn( string $file ): bool => ! $stubs->isExcludedFromAnalysing( $file ) ) );
		sort( $files );
		return $files;
	}

	private function analysis_container( ?string $config = null, int $minimum_level = 8 ): Container {
		$phar = realpath( $this->root() . '/vendor/phpstan/phpstan/phpstan.phar' );
		self::assertIsString( $phar );
		$container = ( new ContainerFactory( $this->root() ) )->create(
			$this->root() . '/.phpunit.cache/analysis-coverage',
			array( 'phar://' . $phar . '/conf/config.level' . $minimum_level . '.neon', $config ?? $this->root() . '/phpstan.neon' ),
			array()
		);
		$this->assert_analysis_bootstraps( $container );
		$level = $container->getParameter( 'level' );
		self::assertTrue( 'max' === $level || (int) $level >= $minimum_level, sprintf( 'Production PHP requires at least level %d.', $minimum_level ) );
		if ( $minimum_level >= 9 ) {
			self::assertTrue( $container->getParameter( 'checkExplicitMixed' ), 'Selective Level 9 requires checkExplicitMixed.' );
		}
		self::assertSame( array(), $container->getParameter( 'ignoreErrors' ), 'Production analysis cannot hide diagnostics.' );
		// @phpstan-ignore phpstanApi.constructor (Use the locked analyzer's real stub matching instead of counting scanned declarations as analyzed bodies.)
		$stubs = new FileExcluder( $container->getByType( FileHelper::class ), $container->getParameter( 'stubFiles' ) );
		foreach ( $this->root_php_files() as $path ) {
			// @phpstan-ignore phpstanApi.method (Guard every maintained file against a silent symbol-only stub exemption.)
			self::assertFalse( $stubs->isExcludedFromAnalysing( $path ), $path );
		}
		return $container;
	}

	/**
	 * @param list<string>|null $paths
	 * @return list<string>
	 */
	private function analysed_files( Container $container, ?array $paths = null ): array {
		$selected = $container->getService( 'fileFinderAnalyse' )->findFiles( $paths ?? $container->getParameter( 'paths' ) )->getFiles();
		self::assertIsArray( $selected );
		$files = array_values( array_filter( $selected, 'is_string' ) );
		self::assertCount( count( $selected ), $files );
		return $files;
	}

	/**
	 * @param list<string> $excluded_paths
	 * @return list<string>
	 */
	private function analysed_files_excluding( Container $container, array $excluded_paths ): array {
		$helper = $container->getByType( FileHelper::class );
		// @phpstan-ignore phpstanApi.constructor, phpstanApi.constructor, phpstanApi.classConstant (Exercise the exact locked analyzer selection implementation rather than an imitation.)
		$finder = new FileFinder( new FileExcluder( $helper, $excluded_paths ), $helper, $container->getParameter( 'fileExtensions' ), $container->getByType( DirectoryWalker::class ) );
		// @phpstan-ignore phpstanApi.method, phpstanApi.method (Use the locked file selection API to prove excluded paths become coverage gaps.)
		return array_values( $finder->findFiles( $container->getParameter( 'paths' ) )->getFiles() );
	}

	private function assert_analysis_bootstraps( Container $container, bool $wordpress = true ): void {
		$phar = realpath( $this->root() . '/vendor/phpstan/phpstan/phpstan.phar' );
		self::assertIsString( $phar );
		$expected = array();
		foreach ( array( 'ReflectionUnionType.php', 'ReflectionAttribute.php', 'Attribute85.php', 'ReflectionIntersectionType.php' ) as $runtime ) {
			$expected[] = 'phar://' . $phar . '/stubs/runtime/' . $runtime;
		}
		if ( $wordpress ) {
			$expected[] = $this->root() . '/vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';
			$expected[] = $this->root() . '/vendor/szepeviktor/phpstan-wordpress/bootstrap.php';
		}
		self::assertSame( $expected, $container->getParameter( 'bootstrapFiles' ), 'Analysis bootstrap execution requires exact reviewed identities.' );
	}

	/** @return list<string> */
	private function shipped_php_files(): array {
		$manifest = preg_split( '/\R/', $this->read_file( $this->root() . '/release-files.txt' ), -1, PREG_SPLIT_NO_EMPTY );
		self::assertIsArray( $manifest );
		$files = array();
		foreach ( $manifest as $entry ) {
			if ( str_starts_with( $entry, '#' ) ) {
				continue;
			}
			$path = $this->root() . '/' . $entry;
			if ( is_dir( $path ) ) {
				foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
					if ( $file instanceof SplFileInfo && $file->isFile() && 'php' === $file->getExtension() ) {
						$files[] = str_replace( '\\', '/', $file->getPathname() );
					}
				}
			} elseif ( 'php' === pathinfo( $path, PATHINFO_EXTENSION ) ) {
				self::assertFileExists( $path );
				$files[] = $path;
			}
		}
		sort( $files );
		return $files;
	}

	/** @param callable(): mixed $callback */
	private function assert_guard_rejects( callable $callback, string $expected_fragment, string $failure_message ): void {
		try {
			$callback();
		} catch ( AssertionFailedError $failure ) {
			self::assertStringContainsString( $expected_fragment, $failure->getMessage() );
			return;
		}
		self::fail( $failure_message );
	}

	/** @return array<int|string, mixed> */
	private function decode_json_array( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/** @param list<string> $subdirs */
	private function create_temp_dir( string $prefix, array $subdirs = array() ): string {
		$directory          = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		$this->temp_paths[] = $directory;
		foreach ( array() === $subdirs ? array( '' ) : $subdirs as $subdir ) {
			$this->make_directory( '' === $subdir ? $directory : $directory . '/' . $subdir, true );
		}
		return $directory;
	}

	/**
	 * @param list<string>          $subdirs
	 * @param array<string, string> $files
	 */
	private function create_runner_fixture( string $prefix, array $subdirs, array $files = array() ): string {
		$fixture = $this->create_temp_dir( $prefix, array_merge( array( 'scripts' ), $subdirs ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Reuse locked dependencies inside test fixtures; cleanup unlinks without traversing.
		self::assertTrue( symlink( $this->root() . '/vendor', $fixture . '/vendor' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy the maintained runner into isolated test fixtures.
		self::assertTrue( copy( $this->root() . '/scripts/analyze-development.php', $fixture . '/scripts/analyze-development.php' ) );
		$this->write_files( $fixture, $files );
		return $fixture;
	}

	private function write_inherited_profile( string $prefix, string $base_profile, string $parameters ): string {
		$path               = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 8 ) ) . '.neon';
		$this->temp_paths[] = $path;
		$this->write_file( $path, "includes:\n\t- " . $this->root() . '/' . $base_profile . "\nparameters:\n" . $parameters );
		return $path;
	}

	private function make_directory( string $path, bool $recursive = false ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only test-owned temporary fixture directories.
		self::assertTrue( mkdir( $path, 0700, $recursive ), 'Failed to create fixture directory: ' . $path );
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write inert source or analyzer configuration inside test-owned fixtures.
		self::assertNotFalse( file_put_contents( $path, $contents ), 'Failed to write fixture file: ' . $path );
	}

	/** @param array<string, string> $files */
	private function write_files( string $root, array $files ): void {
		foreach ( $files as $relative => $contents ) {
			$this->write_file( $root . '/' . $relative, $contents );
		}
	}

	private function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local repository contracts and inert source bytes without executing fixtures.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents, 'Failed to read file: ' . $path );
		return $contents;
	}

	private function remove_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only test-owned fixture files or symlinks.
		self::assertTrue( unlink( $path ), 'Failed to remove fixture file: ' . $path );
	}

	private function remove_tree( string $directory ): void {
		$dirs = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			if ( $entry instanceof SplFileInfo && $entry->isDir() && ! $entry->isLink() ) {
				$dirs[] = $entry->getPathname();
			} elseif ( $entry instanceof SplFileInfo ) {
				$this->remove_file( $entry->getPathname() );
			}
		}
		$dirs[] = $directory;
		foreach ( $dirs as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only empty test-owned fixture directories.
			self::assertTrue( rmdir( $dir ), 'Failed to remove fixture directory: ' . $dir );
		}
	}

	private function root(): string {
		return str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	}
}
