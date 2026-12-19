<?php

declare(strict_types=1);

namespace RAN\Tests\Quality;

use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\DirectoryWalker;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileFinder;
use PHPStan\File\FileHelper;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;

/** Verifies PHPStan level-8 coverage, selective level-9 trust-boundary enforcement, profile guards, and runner isolation. */
final class ProductionAnalysisCoverageTest extends TestCase {

	public function test_every_shipped_core_php_file_is_directly_analysed(): void {
		$container = $this->analysis_container();
		$shipped   = $this->shipped_php_files();
		$analysed  = $container->getService( 'fileFinderAnalyse' )
			->findFiles( $container->getParameter( 'paths' ) )->getFiles();

		self::assertNotEmpty( $shipped );
		self::assertSame( array(), array_values( array_diff( $shipped, $analysed ) ), 'Shipped PHP must be directly analysed, not merely scanned for symbols.' );
	}

	public function test_removing_template_or_asset_roots_exposes_missing_shipped_files(): void {
		$container = $this->analysis_container();
		$shipped   = $this->shipped_php_files();
		$helper    = $container->getByType( FileHelper::class );
		foreach ( array( 'views', 'assets' ) as $directory ) {
			$root     = $this->root() . '/' . $directory;
			$expected = array_values( array_filter( $shipped, static fn( string $file ): bool => str_starts_with( $file, $root . '/' ) ) );
			// @phpstan-ignore phpstanApi.constructor, phpstanApi.constructor, phpstanApi.classConstant (Exercise the locked analyzer's actual exclusion semantics; upgrades must rerun these controls.)
			$finder = new FileFinder( new FileExcluder( $helper, array( $root . '/*' ) ), $helper, $container->getParameter( 'fileExtensions' ), $container->getByType( DirectoryWalker::class ) );
			// @phpstan-ignore phpstanApi.method, phpstanApi.method (Use the locked file selection API to prove an excluded shipping directory becomes a coverage gap.)
			$missing = array_values( array_diff( $shipped, $finder->findFiles( $container->getParameter( 'paths' ) )->getFiles() ) );
			self::assertNotEmpty( $expected );
			self::assertSame( $expected, $missing );
		}
	}

	public function test_an_excluded_shipped_file_fails_the_inventory_comparison(): void {
		$container = $this->analysis_container();
		$shipped   = $this->shipped_php_files();
		$helper    = $container->getByType( FileHelper::class );
		// @phpstan-ignore phpstanApi.constructor, phpstanApi.constructor, phpstanApi.classConstant (Exercise the exact locked analyzer selection implementation rather than an imitation.)
		$finder = new FileFinder( new FileExcluder( $helper, array( $shipped[0] ) ), $helper, $container->getParameter( 'fileExtensions' ), $container->getByType( DirectoryWalker::class ) );
		// @phpstan-ignore phpstanApi.method, phpstanApi.method (Locked analyzer APIs are deliberately covered by this regression suite.)
		$analysed = $finder->findFiles( $container->getParameter( 'paths' ) )->getFiles();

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
		list( $status, $output ) = $this->run_development_runner( $root, array( '--list' ) );
		self::assertSame( 0, $status, $output );
		$profiles = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
		$selected = array();
		foreach ( $profiles as $profile => $paths ) {
			self::assertContains( $profile, array( 'phpstan-development.neon', 'phpstan-integration.neon' ) );
			foreach ( $paths as $path ) {
				$isolated = 1 === preg_match( '~^' . preg_quote( $root, '~' ) . '/tests/(?:WordPress|fixtures|Integration)/~', $path );
				self::assertSame( $isolated ? 'phpstan-integration.neon' : 'phpstan-development.neon', $profile );
				$selected[] = $path;
			}
		}
		sort( $selected );
		self::assertSame( $actual, $selected );
		$container  = $this->analysis_container();
		$production = $container->getService( 'fileFinderAnalyse' )->findFiles( $container->getParameter( 'paths' ) )->getFiles();
		self::assertSame( array(), array_values( array_intersect( $production, $actual ) ) );
		$all     = array_merge( $production, $actual, $expected );
		$tracked = $this->root_php_files();
		self::assertSame( array(), array_values( array_diff( $tracked, $all ) ), 'New first-party roots must enter production or development analysis automatically.' );
	}

	public function test_local_and_ci_composer_graphs_preserve_complete_analysis_once(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the actual canonical command graph.
		$composer = json_decode( (string) file_get_contents( $this->root() . '/composer.json' ), true, 512, JSON_THROW_ON_ERROR );
		$scripts  = $composer['scripts'];
		$expand   = static function ( string $name ) use ( $scripts ): array {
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
			array( '@i18n:fixture:check', '@test:localisation-installed-safety', '@test', '@admin-shell:check', '@lint:syntax', '@standards' ),
			$scripts['check:common']
		);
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
		self::assertSame( array_merge( $expand( 'i18n:check' ), $expand( 'check:common' ), $analysis ), $expand( 'check' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bind command equivalence to the real CI entrypoints.
		$workflow = (string) file_get_contents( $this->root() . '/.github/workflows/quality.yml' );
		self::assertSame( 2, preg_match_all( '/^\s+run: composer (check:repository|analyze:development)$/m', $workflow, $matches ) );
		$ci = array();
		foreach ( $matches[1] as $command ) {
			$ci = array_merge( $ci, $expand( $command ) );
		}
		self::assertSame( $expand( 'check' ), $ci, 'The CI split must neither omit nor duplicate any local PHP command.' );
	}

	public function test_new_development_files_and_body_errors_enter_analysis_automatically(): void {
		$root    = $this->root();
		$fixture = sys_get_temp_dir() . '/ran-core-analysis-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only the private analyzer fixture tree.
		self::assertTrue( mkdir( $fixture . '/scripts', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Exercise a future split under a formerly excluded test role.
		self::assertTrue( mkdir( $fixture . '/tests/Admin', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Include a future installed-host fixture in the runner's second symbol profile.
		self::assertTrue( mkdir( $fixture . '/tests/WordPress', 0700, true ) );
		try {
			$config = "parameters:\n\tlevel: 8\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Reuse only the locked dependency tree; cleanup removes this link without traversing its target.
			self::assertTrue( symlink( $root . '/vendor', $fixture . '/vendor' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Exercise the actual maintained runner, including its invocation loop, in an isolated root.
			self::assertTrue( copy( $root . '/scripts/analyze-development.php', $fixture . '/scripts/analyze-development.php' ) );
			foreach ( array( 'phpstan-development.neon', 'phpstan-integration.neon' ) as $profile ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Both private profiles are deliberately pathless so the real runner supplies each file.
				file_put_contents( $fixture . '/' . $profile, $config );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write inert analyzer configuration only within the private fixture.
			file_put_contents( $fixture . '/analysis.neon', $config );
			foreach ( array( 'scripts/New.php', 'tests/NewRoot.php', 'tests/Admin/Split.php', 'tests/WordPress/New.php' ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write inert PHP to prove broad discovery without a file allowlist.
				file_put_contents( $fixture . '/' . $path, '<?php' );
			}
			self::assertSame( $this->development_files( $fixture ), $this->development_analysed_files( $fixture . '/analysis.neon', false ) );
			list( $status, $output ) = $this->run_development_runner( $fixture, array( '--list' ) );
			self::assertSame( 0, $status, $output );
			$profiles = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
			self::assertSame( array( $fixture . '/tests/WordPress/New.php' ), $profiles['phpstan-integration.neon'] );
			self::assertSame( array( $fixture . '/scripts/New.php', $fixture . '/scripts/analyze-development.php', $fixture . '/tests/Admin/Split.php', $fixture . '/tests/NewRoot.php' ), $profiles['phpstan-development.neon'] );
			list( $status, $output ) = $this->run_development_runner( $fixture, array() );
			self::assertSame( 0, $status, $output );
			foreach ( array( 'tests/Admin/Split.php', 'tests/WordPress/New.php' ) as $relative ) {
				$path = $fixture . '/' . $relative;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Each real runner branch must propagate an actual body diagnostic outside the intentional occurrence allowance.
				file_put_contents( $path, "<?php\nfunction ran_core_accepted(): int { return 'intentional'; } // @phpstan-ignore return.type (Synthetic negative control.)\nfunction ran_core_new(): int { return 'invalid'; }\n" );
				list( $status, $output ) = $this->run_development_runner( $fixture, array() );
				self::assertSame( 1, $status, $output );
				self::assertStringContainsString( 'ran_core_new', $output );
				self::assertStringContainsString( 'return.type', $output );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore the private body before exercising the other profile.
				file_put_contents( $path, '<?php' );
			}
			$path = $fixture . '/tests/Admin/Split.php';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The real locked analyzer must reject an unannotated body violation immediately outside a precise exception.
			file_put_contents( $path, "<?php\nfunction ran_core_accepted(): int { return 'intentional'; } // @phpstan-ignore return.type (Synthetic negative control.)\nfunction ran_core_new(): int { return 'invalid'; }\n" );
			list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $path );
			$diagnostic                       = $this->format_process_output( $stdout, $stderr );
			self::assertSame( 1, $status, $diagnostic );
			self::assertStringContainsString( 'return.type', $stdout, $diagnostic );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Correcting only the adjacent violation must leave the intended exception accepted.
			file_put_contents( $path, "<?php\nfunction ran_core_accepted(): int { return 'intentional'; } // @phpstan-ignore return.type (Synthetic negative control.)\nfunction ran_core_new(): int { return 1; }\n" );
			list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $path );
			self::assertSame( 0, $status, $this->format_process_output( $stdout, $stderr ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The finder must expose a maintained file silently converted into a symbol-only stub.
			file_put_contents( $fixture . '/stub.neon', $config . "\tstubFiles:\n\t\t- tests/Admin/Split.php\n" );
			self::assertNotContains( $path, $this->development_analysed_files( $fixture . '/stub.neon', false ) );
			foreach ( array( 'tests/Admin/template.phtml', 'scripts/template-command' ) as $template_path ) {
				$template_path = $fixture . '/' . $template_path;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Mixed PHP must enter independent development coverage even beyond the old bounded header.
				file_put_contents( $template_path, str_repeat( '<p>Template</p>', 100 ) . '<?php echo 1;' );
				self::assertContains( $template_path, $this->development_files( $fixture ) );
				self::assertNotContains( $template_path, $this->development_analysed_files( $fixture . '/analysis.neon', false ) );
			}
			foreach ( array(
				'<main>Template</main><? echo 7; ?>' => true,
				"\xEF\xBB\xBF<? echo 7; ?>"          => true,
				str_repeat( '<p>Template</p>', 100 ) . '<? echo 7; ?>' => true,
				'<?xmlfoo ?>'                        => true,
				'<?xml version="1.0"?><root/><? echo 7; ?>' => true,
				'<?xml version="1.0"?><root/>'       => false,
				"\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?><root/>" => false,
			) as $source => $expected ) {
				$template_path = $fixture . '/tests/Admin/short.tpl';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Short tags must enter development discovery under either INI setting; genuine XML remains inert.
				file_put_contents( $template_path, $source );
				self::assertSame( $expected, in_array( $template_path, $this->development_files( $fixture ), true ), $source );
			}
		} finally {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this private analyzer fixture, children first.
				$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the now-empty private fixture root.
			rmdir( $fixture );
		}
	}

	public function test_batching_preserves_fixture_worlds_and_reports_new_body_errors(): void {
		$fixture = sys_get_temp_dir() . '/ran-batch-analysis-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only the private runner fixture.
		self::assertTrue( mkdir( $fixture . '/scripts', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Exercise the existing installed-host partition.
		self::assertTrue( mkdir( $fixture . '/tests/WordPress', 0700, true ) );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Reuse locked tools without copying or executing fixture source.
			self::assertTrue( symlink( $this->root() . '/vendor', $fixture . '/vendor' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Exercise the maintained runner rather than an imitation of its partition.
			self::assertTrue( copy( $this->root() . '/scripts/analyze-development.php', $fixture . '/scripts/analyze-development.php' ) );
			$prefix = "<?php\nnamespace RAN\\Tests;\n";
			$clean  = $prefix . 'class BatchCandidate { public function value( \Closure $cb ): int { $fn = static fn( int $v ): int => $v; return $fn( 1 ) + $cb( 1 ) + ( static fn( int $v ): int => $v )( 1 ); } }';
			$setup  = array(
				'phpstan-development.neon'      => "parameters:\n\tlevel: 8\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n",
				'phpstan-integration.neon'      => "parameters:\n\tlevel: 8\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n",
				'tests/First.php'               => $prefix . 'class BatchFirst { public function value(): int { return 1; } }',
				'tests/Candidate.php'           => $clean,
				'tests/WordPress/Installed.php' => $prefix . 'class BatchInstalled { public function installed_error(): int { return 1; } }',
				'tests/WordPress/Sibling.php'   => $prefix . 'class BatchSibling { public static function value(): int { return 1; } }',
				'tests/WordPress/Consumer.php'  => $prefix . 'class BatchConsumer { public function read(): int { return BatchSibling::value(); } }',
			);
			foreach ( $setup as $path => $source ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only this test's inert source and analyzer configuration.
				file_put_contents( $fixture . '/' . $path, $source );
			}
			list( $status, $output ) = $this->run_development_runner( $fixture, array( '--list-batch' ) );
			self::assertSame( 0, $status, $output );
			self::assertSame(
				array( $fixture . '/tests/Candidate.php', $fixture . '/tests/First.php' ),
				json_decode( $output, true, 512, JSON_THROW_ON_ERROR )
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
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Each declaration probe is parsed, never loaded or executed.
				file_put_contents( $fixture . '/tests/Candidate.php', $source );
				list( $status, $output ) = $this->run_development_runner( $fixture, array( '--list-batch' ) );
				self::assertSame( 0, $status, $reason . ': ' . $output );
				$batch = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
				self::assertNotContains( $fixture . '/tests/Candidate.php', $batch, $reason );
				if ( in_array( $reason, array( 'conditional duplicate', 'case variant duplicate' ), true ) ) {
					self::assertNotContains( $fixture . '/tests/First.php', $batch, $reason );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore compatible declarations before invoking the actual analyzer.
			file_put_contents( $fixture . '/tests/Candidate.php', $clean );
			foreach ( array(
				'tests/FunctionA.php' => $prefix . 'function partition_symbol(): int { return 1; }',
				'tests/FunctionB.php' => $prefix . 'function PARTITION_SYMBOL(): string { return "valid"; } function partition_consumer(): int { return PARTITION_SYMBOL(); }',
			) as $path => $source ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Reproduce the incompatible fixture signatures that a naive batch silently masks.
				file_put_contents( $fixture . '/' . $path, $source );
			}
			foreach ( array(
				'tests/Added.php'               => 'BatchAdded',
				'tests/WordPress/Installed.php' => 'BatchInstalled',
			) as $path => $class ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Both batched and isolated branches must report their own real body error.
				file_put_contents( $fixture . '/' . $path, $prefix . 'class ' . $class . ' { public function body_error(): int { return "invalid"; } }' );
			}
			// Serial mode covers all four real diagnostics (including isolated integration class.notFound); parallel workers are covered by the four-worker shards and two-worker passing run.
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 1 );
			self::assertSame( 1, $status, $output );
			self::assertStringContainsString( '1 processes;', $output );
			self::assertStringContainsString( 'BatchAdded::body_error()', $output );
			self::assertStringContainsString( 'BatchInstalled::body_error()', $output );
			self::assertStringContainsString( 'partition_consumer()', $output );
			self::assertStringContainsString( 'BatchSibling', $output );
			self::assertStringContainsString( 'class.notFound', $output );
			self::assertStringContainsString( 'return.type', $output );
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Correct the consumer while retaining the deliberately incompatible fixture declarations.
			file_put_contents( $fixture . '/tests/FunctionB.php', $prefix . 'function PARTITION_SYMBOL(): string { return "valid"; } function partition_consumer(): string { return PARTITION_SYMBOL(); }' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Correct the isolated integration consumer so the full passing run succeeds.
			file_put_contents( $fixture . '/tests/WordPress/Consumer.php', $prefix . 'class BatchConsumer { public function read(): int { return 1; } }' );
			foreach ( array(
				'tests/Added.php'               => 'BatchAdded',
				'tests/WordPress/Installed.php' => 'BatchInstalled',
			) as $path => $class ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Correct only the deliberate body violations.
				file_put_contents( $fixture . '/' . $path, $prefix . 'class ' . $class . ' { public function body_error(): int { return 1; } }' );
			}
			$worker_tmp = $fixture . '/runner-%odd%-tmp';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolate TMPDIR (with paired percent signs to guard NEON escaping) and verify per-worker cache cleanup after completion.
			self::assertTrue( mkdir( $worker_tmp, 0700 ) );
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 2, null, $worker_tmp );
			self::assertSame( 0, $status, $output );
			self::assertStringContainsString( '2 processes;', $output );
			self::assertSame( array( '.', '..' ), scandir( $worker_tmp ), 'Isolated per-worker PHPStan tmpDirs must be removed on completion.' );
			// Duplicate use aliases throw during NameResolver traversal and must stay isolated for PHPStan to report cleanly instead of crashing the runner.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Exercise NameResolver error isolation end to end in the private fixture.
			file_put_contents( $fixture . '/tests/Candidate.php', $prefix . "use Foo\\Bar as DupAlias;\nuse Baz\\Qux as DupAlias;\nclass BatchCandidate {}" );
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 2, null, $worker_tmp );
			self::assertSame( 1, $status, $output );
			self::assertStringContainsString( 'DupAlias', $output );
			self::assertSame( array( '.', '..' ), scandir( $worker_tmp ), 'Isolated per-worker PHPStan tmpDirs must be removed after a failing run.' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore clean fixture before the profile-move check.
			file_put_contents( $fixture . '/tests/Candidate.php', $clean );
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 0 );
			self::assertSame( 2, $status, $output );
			self::assertStringContainsString( 'must be 1, 2 or 4', $output );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move only the private file to prove that profile ownership follows its current path.
			self::assertTrue( rename( $fixture . '/tests/Candidate.php', $fixture . '/tests/WordPress/Candidate.php' ) );
			list( $status, $output ) = $this->run_development_runner( $fixture, array( '--list-batch' ) );
			self::assertSame( 0, $status, $output );
			self::assertSame(
				array( $fixture . '/tests/Added.php', $fixture . '/tests/First.php' ),
				json_decode( $output, true, 512, JSON_THROW_ON_ERROR )
			);
		} finally {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the private fixture without traversing its dependency symlink.
				$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty test-owned fixture root.
			rmdir( $fixture );
		}
	}

	public function test_cross_profile_duplicate_class_names_keep_development_files_isolated(): void {
		$fixture = sys_get_temp_dir() . '/ran-cross-profile-analysis-' . bin2hex( random_bytes( 8 ) );
		foreach ( array( 'scripts', 'tests/WordPress', 'tests/fixtures', 'tests/Integration' ) as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only the private cross-profile collision fixture tree.
			self::assertTrue( mkdir( $fixture . '/' . $dir, 0700, true ) );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Reuse locked tools without copying or executing fixture source.
			self::assertTrue( symlink( $this->root() . '/vendor', $fixture . '/vendor' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Exercise the maintained runner directly in the private fixture.
			self::assertTrue( copy( $this->root() . '/scripts/analyze-development.php', $fixture . '/scripts/analyze-development.php' ) );
			$prefix = "<?php\nnamespace RAN\\Tests;\n";
			$files  = array(
				'phpstan-development.neon'             => "parameters:\n\tlevel: 8\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n",
				'phpstan-integration.neon'             => "parameters:\n\tlevel: 8\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n",
				'tests/Unique.php'                     => $prefix . 'class BatchUnique { public function value(): int { return 1; } }',
				'tests/WordPressPeer.php'              => $prefix . 'class CrossProfileClass { public function value(): int { return 1; } }',
				'tests/FixturePeer.php'                => $prefix . 'interface CrossProfileInterface {}',
				'tests/IntegrationPeer.php'            => $prefix . 'trait CrossProfileTrait {}',
				'tests/WordPress/CollisionClass.php'   => $prefix . 'class CROSSPROFILECLASS { public function value(): string { return "conflict"; } }',
				'tests/fixtures/CollisionContract.php' => $prefix . 'interface crossprofileinterface {}',
				'tests/Integration/CollisionTrait.php' => $prefix . 'trait CROSSPROFILETRAIT {}',
				'tests/WordPress/SyntaxBroken.php'     => $prefix . 'class IntegrationBroken { public function (',
			);
			foreach ( $files as $path => $source ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write inert cross-profile declarations for parser-based partition verification.
				file_put_contents( $fixture . '/' . $path, $source );
			}

			// Cross-profile class, interface, and trait collisions must exclude the matching development files from the shared batch while keeping integration fixtures isolated.
			list( $status, $output ) = $this->run_development_runner( $fixture, array( '--list-batch' ) );
			self::assertSame( 0, $status, $output );
			self::assertSame(
				array( $fixture . '/tests/Unique.php' ),
				json_decode( $output, true, 512, JSON_THROW_ON_ERROR ),
				'Development files sharing case-insensitive class-like names with integration fixtures must stay out of the shared batch.'
			);

			// Real analysis still runs every isolated file and propagates body errors cleanly.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the synthetic syntax error so only the body violation fails analysis.
			unlink( $fixture . '/tests/WordPress/SyntaxBroken.php' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Introduce a real body violation in the now-isolated colliding development file.
			file_put_contents( $fixture . '/tests/WordPressPeer.php', $prefix . 'class CrossProfileClass { public function value(): int { return "invalid"; } }' );
			list( $status, $output ) = $this->run_development_runner( $fixture, array(), 1 );
			self::assertSame( 1, $status, $output );
			self::assertStringContainsString( 'CrossProfileClass::value()', $output );
			self::assertStringContainsString( 'return.type', $output );

			// Removing the colliding integration files lets the development files enter the batch cleanly.
			foreach ( array( 'tests/WordPress/CollisionClass.php', 'tests/fixtures/CollisionContract.php', 'tests/Integration/CollisionTrait.php' ) as $colliding ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the colliding integration fixture to verify the positive control.
				unlink( $fixture . '/' . $colliding );
			}
			list( $status, $output ) = $this->run_development_runner( $fixture, array( '--list-batch' ) );
			self::assertSame( 0, $status, $output );
			self::assertSame(
				array(
					$fixture . '/tests/FixturePeer.php',
					$fixture . '/tests/IntegrationPeer.php',
					$fixture . '/tests/Unique.php',
					$fixture . '/tests/WordPressPeer.php',
				),
				json_decode( $output, true, 512, JSON_THROW_ON_ERROR )
			);
		} finally {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this private fixture without traversing its vendor symlink.
				$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private fixture root.
			rmdir( $fixture );
		}
	}

	public function test_a_future_extensionless_entrypoint_cannot_escape_analysis_coverage(): void {
		$root = sys_get_temp_dir() . '/ran-entrypoint-' . bin2hex( random_bytes( 8 ) );
		$path = $root . '/bin/new-command';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only a private new-root analyzer fixture.
		self::assertTrue( mkdir( $root . '/bin', 0700, true ) );
		try {
			$container = $this->analysis_container();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Use the locked analyzer at level eight for an explicit invalid-body control.
			file_put_contents( $root . '/analysis.neon', "parameters:\n\tlevel: 8\n" );
			foreach ( array( 'new-command', 'template.phtml', 'template.PHTML', 'template.inc', 'template.html', 'template.htm', 'template.custom', 'template.tpl' ) as $name ) {
				$path = $root . '/bin/' . $name;
				foreach ( array( "#!/usr/bin/env php\n", "<main>Template</main>\n", str_repeat( '<p>Template</p>', 100 ) ) as $preamble ) {
					foreach ( array( '1', "'invalid'" ) as $value ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Valid and invalid bodies must both fail closed when their nonstandard path is omitted.
						file_put_contents( $path, $preamble . "<?php\nfunction ran_entrypoint_probe(): int { return " . $value . "; }\n" );
						$selected = $container->getService( 'fileFinderAnalyse' )->findFiles( array( $root . '/bin' ) )->getFiles();
						self::assertNotContains( $path, $selected );
						self::assertContains( $path, array_values( array_diff( $this->root_php_files( $root ), $selected ) ) );
					}
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the current inert fixture.
				unlink( $path );
			}
			foreach ( array(
				'<main>Template</main><? echo 7; ?>' => true,
				"\xEF\xBB\xBF<? echo 7; ?>"          => true,
				str_repeat( '<p>Template</p>', 100 ) . '<? echo 7; ?>' => true,
				'<?xmlfoo ?>'                        => true,
				'<?xml version="1.0"?><root/><? echo 7; ?>' => true,
				'<?xml version="1.0"?><root/>'       => false,
				"\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?><root/>" => false,
			) as $source => $expected ) {
				$path = $root . '/bin/template.custom';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Inspect inert short tags independently of the host INI setting, preserving genuine XML data.
				file_put_contents( $path, $source );
				self::assertSame( $expected, in_array( $path, $this->root_php_files( $root ), true ), $source );
				self::assertNotContains( $path, $container->getService( 'fileFinderAnalyse' )->findFiles( array( $root . '/bin' ) )->getFiles() );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this private template fixture.
			unlink( $path );
			$path = $root . '/bin/new-command';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The locked analyzer must report the omitted invalid body when explicitly selected.
			file_put_contents( $path, "<main>Template</main><?php function ran_entrypoint_probe(): int { return 'invalid'; }" );
			list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $root . '/analysis.neon', $path );
			$diagnostic                       = $this->format_process_output( $stdout, $stderr );
			self::assertSame( 1, $status, $diagnostic );
			self::assertStringContainsString( 'return.type', $stdout, $diagnostic );
		} finally {
			foreach ( array( $path, $root . '/analysis.neon' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned inert source and configuration.
				unlink( $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private fixture directory.
			rmdir( $root . '/bin' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private fixture root.
			rmdir( $root );
		}
	}

	public function test_production_profile_weakening_is_rejected_by_the_real_guard(): void {
		$root    = $this->root();
		$fixture = sys_get_temp_dir() . '/ran-production-profile-' . bin2hex( random_bytes( 8 ) );
		$paths   = array();
		try {
			foreach ( array(
				'Production PHP requires at least level 8.' => "\tlevel: 7\n",
				'Production analysis cannot hide diagnostics.' => "\tignoreErrors:\n\t\t- '#unreviewed suppression#'\n",
				$root . '/RAN/Theme.php' => "\tstubFiles:\n\t\t- " . $root . "/RAN/Theme.php\n",
			) as $expected => $mutation ) {
				$path    = $fixture . '-' . count( $paths ) . '.neon';
				$paths[] = $path;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Mutate only a private profile inheriting the real production configuration, never the canonical file.
				file_put_contents( $path, "includes:\n\t- " . $root . "/phpstan.neon\nparameters:\n" . $mutation );
				try {
					$this->analysis_container( $path );
				} catch ( \PHPUnit\Framework\AssertionFailedError $failure ) {
					self::assertStringContainsString( $expected, $failure->getMessage() );
					continue;
				}
				self::fail( 'The production guard accepted a weakened effective configuration.' );
			}
		} finally {
			foreach ( $paths as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the unique private configuration fixture.
				unlink( $path );
			}
		}
	}

	public function test_selective_level_nine_profile_covers_trust_boundaries_without_baselines(): void {
		$root      = $this->root();
		$expected  = array(
			$root . '/RAN/Secrets',
			$root . '/RAN/Webhook',
			$root . '/RAN/RepositoryProvider',
			$root . '/RAN/Portability',
		);
		$container = $this->analysis_container( $root . '/phpstan-level9.neon', 9 );
		self::assertTrue( $container->getParameter( 'checkExplicitMixed' ), 'Selective Level 9 must enforce explicit mixed checking.' );
		self::assertSame( $expected, $container->getParameter( 'paths' ), 'Selective Level 9 must target only the four reviewed trust boundaries.' );
		$analysed = $container->getService( 'fileFinderAnalyse' )->findFiles( $container->getParameter( 'paths' ) )->getFiles();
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

		$fixture = sys_get_temp_dir() . '/ran-level9-profile-' . bin2hex( random_bytes( 8 ) );
		$paths   = array();
		try {
			foreach ( array(
				'Production PHP requires at least level 9.'      => "\tlevel: 8\n",
				'Selective Level 9 requires checkExplicitMixed.' => "\tcheckExplicitMixed: false\n",
				'Production analysis cannot hide diagnostics.'   => "\tignoreErrors:\n\t\t- '#unreviewed suppression#'\n",
			) as $expected_error => $mutation ) {
				$path    = $fixture . '-' . count( $paths ) . '.neon';
				$paths[] = $path;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Mutate only a private profile inheriting phpstan-level9.neon, never the canonical file.
				file_put_contents( $path, "includes:\n\t- " . $root . "/phpstan-level9.neon\nparameters:\n" . $mutation );
				try {
					$this->analysis_container( $path, 9 );
				} catch ( \PHPUnit\Framework\AssertionFailedError $failure ) {
					self::assertStringContainsString( $expected_error, $failure->getMessage() );
					continue;
				}
				self::fail( 'The selective Level 9 guard accepted a weakened effective configuration.' );
			}
		} finally {
			foreach ( $paths as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the unique private configuration fixture.
				unlink( $path );
			}
		}
	}

	public function test_development_profile_level_seven_is_rejected_by_the_real_guard(): void {
		$path = sys_get_temp_dir() . '/ran-development-level-' . bin2hex( random_bytes( 8 ) ) . '.neon';
		try {
			foreach ( array( 'phpstan-development.neon', 'phpstan-integration.neon' ) as $profile ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Downgrade only a private inherited profile, never the canonical configuration.
				file_put_contents( $path, "includes:\n\t- " . $this->root() . '/' . $profile . "\nparameters:\n\tlevel: 7\n" );
				try {
					$this->development_analysed_files( $path );
				} catch ( \PHPUnit\Framework\AssertionFailedError $failure ) {
					self::assertStringContainsString( 'Maintained development PHP requires at least level 8.', $failure->getMessage() );
					continue;
				}
				self::fail( 'The development guard accepted level seven.' );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned configuration.
			unlink( $path );
		}
	}

	public function test_bootstrap_early_success_cannot_replace_analysis(): void {
		$fixture = sys_get_temp_dir() . '/ran-bootstrap-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only a private analyzer fixture.
		self::assertTrue( mkdir( $fixture, 0700 ) );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- This missing iterable type requires level six and proves diagnostics disappear if an unreviewed bootstrap terminates analysis.
			file_put_contents( $fixture . '/invalid.php', '<?php function ran_bootstrap_probe( array $values ): void {}' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The disposable bootstrap intentionally terminates only its analyzer subprocess.
			file_put_contents( $fixture . '/stop.php', '<?php exit( 0 );' );
			foreach ( array( 'phpstan.neon', 'phpstan-level9.neon', 'phpstan-development.neon', 'phpstan-integration.neon' ) as $profile ) {
				$config = "includes:\n\t- " . $this->root() . '/' . $profile . "\n";
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preserve the canonical profile and mutate only this private inherited configuration.
				file_put_contents( $fixture . '/analysis.neon', $config );
				list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $fixture . '/invalid.php' );
				$diagnostic                       = $this->format_process_output( $stdout, $stderr );
				self::assertSame( 1, $status, $diagnostic );
				$json_start = strpos( $stdout, '{"totals"' );
				self::assertNotFalse( $json_start, $diagnostic );
				$report = json_decode( explode( "\n", substr( $stdout, $json_start ) )[0], true, 512, JSON_THROW_ON_ERROR );
				self::assertSame( 'missingType.iterableValue', $report['files'][ $fixture . '/invalid.php' ]['messages'][0]['identifier'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Demonstrate real successful early exit before requiring the independent guard to reject the bootstrap.
				file_put_contents( $fixture . '/analysis.neon', $config . "parameters:\n\tbootstrapFiles:\n\t\t- " . $fixture . "/stop.php\n" );
				list( $status, $stdout, $stderr ) = $this->analyse_development_fixture( $fixture . '/analysis.neon', $fixture . '/invalid.php' );
				$diagnostic                       = $this->format_process_output( $stdout, $stderr );
				self::assertSame( 0, $status, $diagnostic );
				self::assertSame( '', $stdout, $diagnostic );
				try {
					if ( in_array( $profile, array( 'phpstan.neon', 'phpstan-level9.neon' ), true ) ) {
						$this->analysis_container( $fixture . '/analysis.neon', 'phpstan-level9.neon' === $profile ? 9 : 8 );
					} else {
						$this->development_analysed_files( $fixture . '/analysis.neon' );
					}
				} catch ( \PHPUnit\Framework\AssertionFailedError $failure ) {
					self::assertStringContainsString( 'Analysis bootstrap execution requires exact reviewed identities.', $failure->getMessage() );
					continue;
				}
				self::fail( 'An unreviewed bootstrap replaced analysis with successful early exit.' );
			}
		} finally {
			foreach ( array( 'invalid.php', 'stop.php', 'analysis.neon' ) as $name ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned fixture.
				unlink( $fixture . '/' . $name );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private fixture directory.
			rmdir( $fixture );
		}
	}

	public function test_analyse_development_fixture_isolates_stdout_from_stderr(): void {
		$fixture = sys_get_temp_dir() . '/ran-streams-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only a private stream-isolation fixture.
		self::assertTrue( mkdir( $fixture, 0700 ) );
		try {
			$warning = 'PHP Warning:  PHP Startup: simulated_module: Unable to initialize module';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Provide a minimal valid analysis target for the disposable fixture.
			file_put_contents( $fixture . '/target.php', '<?php function ran_stream_probe(): int { return 1; }' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate host PHP startup noise on stderr during an early-exit bootstrap.
			file_put_contents( $fixture . '/stderr-stop.php', "<?php fwrite( STDERR, \"{$warning}\\n\" ); exit( 0 );" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate mixed stderr noise and stdout output to ensure stdout detection remains strict.
			file_put_contents( $fixture . '/stdout-stop.php', "<?php fwrite( STDERR, \"{$warning}\\n\" ); echo \"unexpected-stdout\\n\"; exit( 0 );" );

			foreach ( array(
				'stderr-stop.php' => '',
				'stdout-stop.php' => 'unexpected-stdout',
			) as $bootstrap => $expected_stdout ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Point the private config at the current early-exit bootstrap fixture.
				file_put_contents( $fixture . '/analysis.neon', "parameters:\n\tlevel: 8\n\tparallel:\n\t\tmaximumNumberOfProcesses: 1\n\tbootstrapFiles:\n\t\t- " . $fixture . '/' . $bootstrap . "\n" );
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
		} finally {
			foreach ( array( 'target.php', 'stderr-stop.php', 'stdout-stop.php', 'analysis.neon' ) as $name ) {
				if ( is_file( $fixture . '/' . $name ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned stream fixture.
					unlink( $fixture . '/' . $name );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private fixture directory.
			rmdir( $fixture );
		}
	}

	public function test_root_php_files_ignores_build_directory(): void {
		$fixture = sys_get_temp_dir() . '/ran-build-exclusion-' . bin2hex( random_bytes( 8 ) );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only a private build-exclusion fixture.
			self::assertTrue( mkdir( $fixture . '/build/nested', 0700, true ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a positive-control source directory inside the private fixture.
			self::assertTrue( mkdir( $fixture . '/src', 0700, true ) );
			$files = array(
				'src/tracked.php'         => '<?php function ran_build_exclusion_tracked(): int { return 1; }',
				'build/staged.php'        => '<?php function ran_build_exclusion_staged(): int { return 1; }',
				'build/nested/plugin.php' => '<?php function ran_build_exclusion_nested(): int { return 1; }',
				'build/ran-booster.zip'   => "PK\x03\x04<?php echo 1;",
			);
			foreach ( $files as $relative => $contents ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write inert PHP and archive bytes only inside the private fixture.
				file_put_contents( $fixture . '/' . $relative, $contents );
			}

			self::assertSame(
				array( str_replace( '\\', '/', $fixture ) . '/src/tracked.php' ),
				$this->root_php_files( $fixture ),
				'Local build/ artifacts must be ignored while PHP outside build/ remains discovered.'
			);
		} finally {
			if ( is_dir( $fixture ) ) {
				foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this private build-exclusion fixture, children first.
					$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty private build-exclusion fixture root.
				rmdir( $fixture );
			}
		}
	}

	/** @return list<string> */
	private function root_php_files( ?string $root = null ): array {
		$root   ??= $this->root();
		$files    = array();
		$iterator = new \RecursiveCallbackFilterIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), static fn( \SplFileInfo $file ): bool => ! in_array( $file->getFilename(), array( '.git', 'vendor', 'node_modules', 'ran-booster-workbench', '.phpunit.cache', '.plugin-check', 'coverage', 'build' ), true ) );
		foreach ( new RecursiveIteratorIterator( $iterator ) as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$extension = strtolower( $file->getExtension() );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Discover inert PHP/template bodies, including HTML preambles; never execute source.
			$header = file_get_contents( $file->getPathname() );
			self::assertIsString( $header );
			// Only actual data and declared shell fixtures retain embedded PHP examples.
			$json_data   = 'json' === $extension && null !== json_decode( $header );
			$shell       = 'sh' === $extension && 1 === preg_match( '~\A#!(?:/usr/bin/env[ \t]+bash|/bin/bash)(?:[ \t][^\r\n]*)?\r?\n~', $header );
			$relative    = substr( $file->getPathname(), strlen( $root ) + 1 );
			$binary_data = isset( StandardsCoverageTest::INERT_BINARY_FILES[ $relative ] ) && hash_equals( StandardsCoverageTest::INERT_BINARY_FILES[ $relative ], hash( 'sha256', $header ) );
			$template    = 'md' !== $extension && ! $json_data && ! $shell && ! $binary_data;
			// Strip only a genuine leading XML declaration; later processing instructions remain visible.
			$xml_declaration = '~\A(?:\xEF\xBB\xBF)?<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"1\.[01]"|\'1\.[01]\')(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(?:"[A-Za-z][A-Za-z0-9._-]*"|\'[A-Za-z][A-Za-z0-9._-]*\'))?(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(?:"(?:yes|no)"|\'(?:yes|no)\'))?[ \t\r\n]*\?>~';
			$header          = preg_replace( $xml_declaration, '', $header ) ?? $header;
			if ( in_array( $extension, array( 'php', 'phtml' ), true ) || preg_match( $template ? '/<\?/' : '/\A(?:\xEF\xBB\xBF)?(?:#![^\r\n]*\R)?\s*<\?/', $header ) ) {
				$files[] = str_replace( '\\', '/', $file->getPathname() );
			}
		}
		sort( $files );
		return $files;
	}

	/** @param list<string> $arguments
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
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Query only the maintained runner's real selection; do not execute analyzed fixtures.
		$process = proc_open(
			array( PHP_BINARY, $root . '/scripts/analyze-development.php', ...$arguments ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$root,
			$environment
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only the runner stdout pipe owned by this probe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only the runner stderr pipe owned by this probe.
		fclose( $pipes[2] );
		return array( proc_close( $process ), $output );
	}

	/**
	 * Run the locked PHPStan binary against a single fixture file with stdout isolated from stderr.
	 *
	 * @return array{int, string, string}
	 */
	private function analyse_development_fixture( string $config, string $file ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Invoke only the locked local analyzer against the private fixture to prove actual body diagnostics.
		$process = proc_open(
			array( PHP_BINARY, $this->root() . '/vendor/bin/phpstan', 'analyse', '--configuration=' . $config, '--no-progress', '--error-format=json', $file ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			dirname( $config )
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the test-owned analyzer stdout pipe.
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the test-owned analyzer stderr pipe.
		self::assertIsString( $stdout );
		self::assertIsString( $stderr );
		return array( proc_close( $process ), $stdout, $stderr );
	}

	private function format_process_output( string $stdout, string $stderr ): string {
		if ( '' === $stdout ) {
			return $stderr;
		}
		if ( '' === $stderr ) {
			return $stdout;
		}
		return $stdout . "\n" . $stderr;
	}

	/** @return list<string> */
	private function development_files( string $root ): array {
		$files = array();
		foreach ( array( 'scripts', 'tests' ) as $role ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $role, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				$extension = strtolower( $file->getExtension() );
				$header    = file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read inert PHP/template bytes, including HTML preambles; never execute fixtures.
				self::assertIsString( $header );
				// Only actual data and declared shell fixtures retain embedded PHP examples.
				$json_data   = 'json' === $extension && null !== json_decode( $header );
				$shell       = 'sh' === $extension && 1 === preg_match( '~\A#!(?:/usr/bin/env[ \t]+bash|/bin/bash)(?:[ \t][^\r\n]*)?\r?\n~', $header );
				$relative    = substr( $file->getPathname(), strlen( $root ) + 1 );
				$binary_data = isset( StandardsCoverageTest::INERT_BINARY_FILES[ $relative ] ) && hash_equals( StandardsCoverageTest::INERT_BINARY_FILES[ $relative ], hash( 'sha256', $header ) );
				$template    = 'md' !== $extension && ! $json_data && ! $shell && ! $binary_data;
				// Strip only a genuine leading XML declaration; later processing instructions remain visible.
				$xml_declaration = '~\A(?:\xEF\xBB\xBF)?<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"1\.[01]"|\'1\.[01]\')(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(?:"[A-Za-z][A-Za-z0-9._-]*"|\'[A-Za-z][A-Za-z0-9._-]*\'))?(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(?:"(?:yes|no)"|\'(?:yes|no)\'))?[ \t\r\n]*\?>~';
				$header          = preg_replace( $xml_declaration, '', $header ) ?? $header;
				if ( in_array( $extension, array( 'php', 'phtml' ), true ) || preg_match( $template ? '/<\?/' : '/\A(?:\xEF\xBB\xBF)?(?:#![^\r\n]*\R)?\s*<\?/', $header ) ) {
					$files[] = str_replace( '\\', '/', $file->getPathname() );
				}
			}
		}
		sort( $files );
		return $files;
	}

	/** @return list<string> */
	private function development_analysed_files( string $config, bool $wordpress = true ): array {
		$container = ( new ContainerFactory( $this->root() ) )->create( $this->root() . '/.phpunit.cache/development-coverage', array( $config ), array() );
		$this->assert_analysis_bootstraps( $container, $wordpress );
		$level = $container->getParameter( 'level' );
		self::assertTrue( 'max' === $level || (int) $level >= 8, 'Maintained development PHP requires at least level 8.' );
		self::assertSame( array(), $container->getParameter( 'ignoreErrors' ), 'Development analysis must not hide diagnostics.' );
		self::assertSame( array(), $container->getParameter( 'paths' ), 'Only the runner may select the per-file analysis target.' );
		$files = $container->getService( 'fileFinderAnalyse' )->findFiles( array( dirname( $config ) . '/scripts', dirname( $config ) . '/tests' ) )->getFiles();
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
			array(
				'phar://' . $phar . '/conf/config.level' . $minimum_level . '.neon',
				$config ?? $this->root() . '/phpstan.neon',
			),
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
		$manifest = file( $this->root() . '/release-files.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file -- Read the local release allowlist for this CLI contract.
		self::assertIsArray( $manifest );
		$files = array();
		foreach ( $manifest as $entry ) {
			if ( str_starts_with( $entry, '#' ) ) {
				continue;
			}
			$path = $this->root() . '/' . $entry;
			if ( is_dir( $path ) ) {
				foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
					if ( $file->isFile() && 'php' === $file->getExtension() ) {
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

	private function root(): string {
		return str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	}
}
