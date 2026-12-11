<?php

declare(strict_types=1);

use PHPStan\DependencyInjection\ContainerFactory;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

require dirname( __DIR__ ) . '/vendor/autoload.php';

$ran_booster_analysis_status = ( static function (): int {
	$started   = hrtime( true );
	$root      = dirname( __DIR__ );
	$config    = $root . '/phpstan-development.neon';
	$container = ( new ContainerFactory( $root ) )->create( $root . '/.phpunit.cache/test-analysis', array( $config ), array() );
	$files     = $container->getService( 'fileFinderAnalyse' )->findFiles( array( $root . '/scripts', $root . '/tests' ) )->getFiles();
	sort( $files );
	$profiles = array();
	foreach ( $files as $file ) {
		$isolated               = preg_match( '~^' . preg_quote( $root, '~' ) . '/tests/(?:WordPress|fixtures|Integration)/~', $file );
		$profile                = $isolated ? 'phpstan-integration.neon' : 'phpstan-development.neon';
		$profiles[ $profile ][] = $file;
	}
	$arguments = array_slice( $GLOBALS['argv'] ?? array(), 1 );
	if ( array( '--list' ) === $arguments ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit machine-readable CLI selection evidence without HTML escaping.
		echo json_encode( $profiles, JSON_THROW_ON_ERROR ) . "\n";
		return 0;
	}
	if ( ! in_array( $arguments, array( array(), array( '--list-batch' ) ), true ) || array() === $files ) {
		return 2;
	}
	$parser                = ( new ParserFactory() )->createForNewestSupportedVersion();
	$finder                = new NodeFinder();
	$class_candidates      = array_fill_keys( $files, true );
	$procedural_candidates = array_fill_keys( $profiles['phpstan-integration.neon'] ?? array(), true );
	$classes               = array();
	$defining_name_pattern = '/^(?:\\\\)?(?:define|class_alias)$/i';
	/**
	 * Determine whether a non-Name FuncCall could invoke define()/class_alias().
	 *
	 * @param array<string, bool> $top_closure_vars Top-level variables assigned only closure/arrow-function literals.
	 */
	$is_defining_dynamic_call = static function ( Node\Expr\FuncCall $call, array $top_closure_vars ) use ( $finder, $defining_name_pattern ): bool {
		if ( $call->name instanceof Node\Expr\Closure || $call->name instanceof Node\Expr\ArrowFunction ) {
			return false;
		}
		$enclosing_function = null;
		$inside_class       = false;
		$parent             = $call->getAttribute( 'parent' );
		while ( $parent instanceof Node ) {
			if ( null === $enclosing_function && $parent instanceof Node\FunctionLike ) {
				$enclosing_function = $parent;
			}
			if ( $parent instanceof Node\Stmt\ClassLike ) {
				$inside_class = true;
				break;
			}
			$parent = $parent->getAttribute( 'parent' );
		}
		if ( ! $inside_class ) {
			return ! ( $call->name instanceof Node\Expr\Variable
				&& is_string( $call->name->name )
				&& ( $top_closure_vars[ $call->name->name ] ?? false ) );
		}
		if ( $call->name instanceof Node\Scalar\String_ ) {
			return true;
		}
		if ( $call->name instanceof Node\Expr\Variable && is_string( $call->name->name ) && $enclosing_function instanceof Node\FunctionLike ) {
			$target = $call->name->name;
			foreach ( $finder->findInstanceOf( $enclosing_function, Node\Expr\Assign::class ) as $assign ) {
				if ( $assign->var instanceof Node\Expr\Variable
					&& $assign->var->name === $target
					&& $assign->expr instanceof Node\Scalar\String_
					&& 1 === preg_match( $defining_name_pattern, $assign->expr->value ) ) {
					return true;
				}
			}
		}
		return false;
	};
	foreach ( $files as $file ) {
		// Parse declarations without loading executable fixture code or trusting an analysis result cache.
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read discovered maintained source only for the conservative execution partition.
			$nodes     = $parser->parse( (string) file_get_contents( $file ) ) ?? array();
			$traverser = new NodeTraverser( new NameResolver(), new ParentConnectingVisitor() );
			$nodes     = $traverser->traverse( $nodes );
		} catch ( PhpParserError ) {
			// Leave files with parse or name-resolution errors isolated so PHPStan reports the failure directly.
			unset( $class_candidates[ $file ], $procedural_candidates[ $file ] );
			continue;
		}
		$top_closure_vars = array();
		foreach ( $finder->findInstanceOf( $nodes, Node\Expr\Assign::class ) as $assign ) {
			if ( ! $assign->var instanceof Node\Expr\Variable || ! is_string( $assign->var->name ) ) {
				continue;
			}
			$parent       = $assign->getAttribute( 'parent' );
			$inside_class = false;
			while ( $parent instanceof Node ) {
				if ( $parent instanceof Node\Stmt\ClassLike || $parent instanceof Node\FunctionLike ) {
					$inside_class = true;
					break;
				}
				$parent = $parent->getAttribute( 'parent' );
			}
			if ( $inside_class ) {
				continue;
			}
			$var_name                      = $assign->var->name;
			$is_closure                    = $assign->expr instanceof Node\Expr\Closure || $assign->expr instanceof Node\Expr\ArrowFunction;
			$top_closure_vars[ $var_name ] = array_key_exists( $var_name, $top_closure_vars )
				? ( $top_closure_vars[ $var_name ] && $is_closure )
				: $is_closure;
		}
		$named = false;
		foreach ( $finder->find(
			$nodes,
			static fn( Node $node ): bool => $node instanceof Node\Stmt\ClassLike
				|| $node instanceof Node\Stmt\Function_
				|| $node instanceof Node\Stmt\Const_
				|| $node instanceof Node\Expr\Eval_
				|| $node instanceof Node\Expr\FuncCall
		) as $node ) {
			if ( $node instanceof Node\Stmt\ClassLike ) {
				if ( null === $node->name ) {
					continue;
				}
				$named = true;
				unset( $procedural_candidates[ $file ] );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PhpParser owns the resolved namespacedName property.
				$name               = strtolower( (string) $node->namespacedName );
				$classes[ $name ][] = $file;
				if ( ! str_starts_with( $name, 'ran\\tests\\' ) ) {
					unset( $class_candidates[ $file ] );
				}
			} elseif ( $node instanceof Node\Expr\FuncCall ) {
				// Aliases are resolved above. Defining calls and potentially-defining dynamic calls retain their isolated world.
				if ( $node->name instanceof Node\Name ) {
					if ( preg_match( '/(?:^|\\\\)(?:define|class_alias)$/i', $node->name->toString() ) ) {
						unset( $class_candidates[ $file ], $procedural_candidates[ $file ] );
					}
				} elseif ( $is_defining_dynamic_call( $node, $top_closure_vars ) ) {
					unset( $class_candidates[ $file ], $procedural_candidates[ $file ] );
				}
			} else {
				unset( $class_candidates[ $file ], $procedural_candidates[ $file ] );
			}
		}
		if ( ! $named ) {
			unset( $class_candidates[ $file ] );
		}
	}
	foreach ( $classes as $declarations ) {
		if ( count( $declarations ) > 1 ) {
			foreach ( $declarations as $file ) {
				unset( $class_candidates[ $file ] );
			}
		}
	}
	$profile_batches = array();
	$batched_total   = 0;
	foreach ( $profiles as $profile => $selected ) {
		$class_batch      = array_values( array_filter( $selected, static fn( string $file ): bool => isset( $class_candidates[ $file ] ) ) );
		$procedural_batch = array_values( array_filter( $selected, static fn( string $file ): bool => isset( $procedural_candidates[ $file ] ) ) );
		$combined         = array_merge( $class_batch, $procedural_batch );
		sort( $combined );
		$profile_batches[ $profile ] = array(
			'classes'    => $class_batch,
			'procedural' => $procedural_batch,
			'all'        => $combined,
		);
		$batched_total              += count( $combined );
	}
	if ( array( '--list-batch' ) === $arguments ) {
		$listed_batches = array();
		foreach ( $profile_batches as $profile => $entry ) {
			$listed_batches[ $profile ] = $entry['all'];
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit the actual per-profile batches for independent coverage and isolation controls.
		echo json_encode( $listed_batches, JSON_THROW_ON_ERROR ) . "\n";
		return 0;
	}
	$workers = getenv( 'PHPSTAN_DEVELOPMENT_PROCESSES' );
	$workers = false === $workers || '' === $workers ? '1' : $workers;
	if ( ! in_array( $workers, array( '1', '2', '4' ), true ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report invalid CLI configuration to standard error.
		fwrite( STDERR, "PHPSTAN_DEVELOPMENT_PROCESSES must be 1, 2 or 4.\n" );
		return 2;
	}
	// CI may divide the complete group list between jobs; every group stays whole and unset runs all of them.
	$shard = getenv( 'PHPSTAN_DEVELOPMENT_SHARD' );
	$shard = false === $shard || '' === $shard ? '1/1' : $shard;
	if ( 1 !== preg_match( '~\A([1-9])/([1-9])\z~D', $shard, $part ) || (int) $part[1] > (int) $part[2] ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report invalid CLI configuration to standard error.
		fwrite( STDERR, "PHPSTAN_DEVELOPMENT_SHARD must be N/M with 1 <= N <= M <= 9.\n" );
		return 2;
	}
	$all = array();
	foreach ( $profiles as $profile => $selected ) {
		$entry   = $profile_batches[ $profile ] ?? array(
			'classes'    => array(),
			'procedural' => array(),
			'all'        => array(),
		);
		$batched = $entry['all'];
		$groups  = array_map( static fn( string $file ): array => array( $file ), array_values( array_diff( $selected, $batched ) ) );
		if ( array() !== $entry['procedural'] ) {
			array_unshift( $groups, $entry['procedural'] );
		}
		if ( array() !== $entry['classes'] ) {
			array_unshift( $groups, $entry['classes'] );
		}
		foreach ( $groups as $group ) {
			$all[] = array( $profile, $group );
		}
	}
	// Order larger groups first so the batch starts immediately and shards balance by estimated work rather than raw group index.
	usort(
		$all,
		static function ( array $left, array $right ): int {
			$size_order = count( $right[1] ) <=> count( $left[1] );
			if ( 0 !== $size_order ) {
				return $size_order;
			}
			$profile_order = strcmp( $left[0], $right[0] );
			return 0 !== $profile_order ? $profile_order : strcmp( $left[1][0], $right[1][0] );
		}
	);
	$shard_index = (int) $part[1] - 1;
	$shard_count = (int) $part[2];
	$shard_loads = array_fill( 0, $shard_count, 0 );
	$queue       = array();
	foreach ( $all as $item ) {
		$target = 0;
		for ( $candidate = 1; $candidate < $shard_count; ++$candidate ) {
			if ( $shard_loads[ $candidate ] < $shard_loads[ $target ] ) {
				$target = $candidate;
			}
		}
		$file_count              = count( $item[1] );
		$shard_loads[ $target ] += 1 + (int) ceil( ( $file_count - 1 ) / 12 );
		if ( $target === $shard_index ) {
			$queue[] = $item;
		}
	}
	$status = 0;
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Report numeric CLI coverage and process counts, not HTML.
	printf( "Development analysis: %d files; %d batched; %d isolated; %s processes; shard %s: %d of %d groups.\n", count( $files ), $batched_total, count( $files ) - $batched_total, $workers, $shard, count( $queue ), count( $all ) );
	$max_workers = (int) $workers;
	$runner_tmp  = sys_get_temp_dir() . '/ran-phpstan-dev-' . bin2hex( random_bytes( 8 ) );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private per-run directory for isolated worker tmpDirs and wrapper configs.
	if ( ! mkdir( $runner_tmp, 0700, true ) ) {
		return 2;
	}
	$neon_quote   = static fn( string $value ): string => "'" . str_replace( array( '%', "'" ), array( '%%', "''" ), $value ) . "'";
	$null_input   = 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null';
	$worker_slots = array();
	$running      = array();
	try {
		$free_slots = range( 0, $max_workers - 1 );
		while ( array() !== $queue || array() !== $running ) {
			while ( 2 !== $status && array() !== $queue && array() !== $free_slots ) {
				$slot                    = array_shift( $free_slots );
				list( $profile, $group ) = array_shift( $queue );
				$slot_key                = $slot . ':' . $profile;
				if ( ! isset( $worker_slots[ $slot_key ] ) ) {
					$profile_slug = preg_replace( '/[^a-z0-9_-]+/i', '-', $profile );
					$slot_tmp     = $runner_tmp . '/worker-' . $slot . '-' . ( is_string( $profile_slug ) ? $profile_slug : 'profile' );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolate each concurrent worker's PHPStan container and cache directory.
					if ( ! mkdir( $slot_tmp, 0700, true ) ) {
						$status = 2;
						break;
					}
					$wrapper_config = $runner_tmp . '/worker-' . $slot . '-' . ( is_string( $profile_slug ) ? $profile_slug : 'profile' ) . '.neon';
					$wrapper_body   = "includes:\n\t- " . $neon_quote( $root . '/' . $profile ) . "\n\nparameters:\n\ttmpDir: " . $neon_quote( $slot_tmp ) . "\n";
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a private worker config overriding only tmpDir.
					if ( false === file_put_contents( $wrapper_config, $wrapper_body ) ) {
						$status = 2;
						break;
					}
					$worker_slots[ $slot_key ] = array( $wrapper_config, $slot_tmp );
				}
				list( $slot_config, $slot_tmp ) = $worker_slots[ $slot_key ];
				// Clear any prior resultCache.php before reusing a worker's compiled container so isolated fixture worlds never share cached results.
				$result_cache = $slot_tmp . '/resultCache.php';
				if ( is_file( $result_cache ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this worker slot's private result cache between groups.
					unlink( $result_cache );
				}
				// Each child retains its own PHP process and file selection. Temporary files avoid pipe deadlocks and interleaved diagnostics.
				$output = tmpfile();
				if ( false === $output ) {
					$status = 2;
					break;
				}
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Concurrent analyzers retain isolated symbol worlds and never execute fixture source.
				$process = proc_open(
					array_merge( array( PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '--configuration=' . $slot_config, '--no-progress', '--memory-limit=1G' ), $group ),
					array(
						0 => array( 'file', $null_input, 'r' ),
						1 => $output,
						2 => $output,
					),
					$pipes,
					$root
				);
				if ( ! is_resource( $process ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the private temporary stream also removes it.
					fclose( $output );
					$status = 2;
					break;
				}
				$running[ $slot ] = array( $process, $output );
			}
			if ( array() === $running ) {
				break;
			}
			$reaped = false;
			foreach ( $running as $slot => list( $process, $output ) ) {
				if ( 1 === $max_workers || 2 === $status ) {
					$exit_code = proc_close( $process );
				} else {
					$proc_status = proc_get_status( $process );
					if ( $proc_status['running'] ) {
						continue;
					}
					$reported_code = $proc_status['exitcode'];
					$closed_code   = proc_close( $process );
					$exit_code     = -1 !== $reported_code ? $reported_code : $closed_code;
				}
				if ( 0 !== $exit_code ) {
					$status = max( 1, $status );
				}
				rewind( $output );
				stream_copy_to_stream( $output, STDOUT );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the completed child output and remove its private temporary file.
				fclose( $output );
				unset( $running[ $slot ] );
				$free_slots[] = $slot;
				$reaped       = true;
			}
			if ( ! $reaped ) {
				usleep( 20000 );
			}
		}
	} finally {
		foreach ( $running as list( $process, $output ) ) {
			proc_close( $process );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Clean up any remaining child temporary stream on abnormal exit.
			fclose( $output );
		}
		if ( is_dir( $runner_tmp ) ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $runner_tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
				if ( ! $entry instanceof SplFileInfo ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this runner's private per-worker cache directory.
				$entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the now-empty runner temporary root.
			rmdir( $runner_tmp );
		}
	}
	if ( 2 === $status ) {
		return $status;
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Report numeric CLI timing for the complete development stage.
	printf( "Development analysis completed in %.2f seconds.\n", ( hrtime( true ) - $started ) / 1000000000 );
	return $status;
} )();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The closure returns only an integer CLI status; exit emits no response body.
exit( $ran_booster_analysis_status );
