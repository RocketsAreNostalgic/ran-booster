<?php
/**
 * Deterministic PHPUnit "Unit Tests" shard runner backed by phpunit.xml.
 *
 * When PHPUNIT_UNIT_SHARD is unset or 1/1, delegates directly to PHPUnit's
 * full "Unit Tests" testsuite. When set to N/M (1 <= N <= M <= 9), discovers
 * the exact testsuite file list from phpunit.xml, partitions standalone heavy
 * contract suites alongside the cohesive domain unit cohort via deterministic
 * LPT bin-packing, verifies union/disjoint completeness before execution, and
 * runs only shard N.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

$ran_booster_phpunit_shard_status = ( static function (): int {
	$root        = dirname( __DIR__ );
	$config_path = $root . '/phpunit.xml';
	$arguments   = array_slice( $GLOBALS['argv'] ?? array(), 1 );

	$discover_unit_files = static function ( string $repo_root, string $xml_path ): array {
		if ( ! is_file( $xml_path ) ) {
			throw new RuntimeException( 'phpunit.xml not found.' );
		}

		$dom = new DOMDocument();
		if ( ! $dom->load( $xml_path ) ) {
			throw new RuntimeException( 'Unable to parse phpunit.xml.' );
		}

		$xpath      = new DOMXPath( $dom );
		$suite_list = $xpath->query( '/phpunit/testsuites/testsuite[@name="Unit Tests"]' );
		if ( ! $suite_list instanceof DOMNodeList || 1 !== $suite_list->length ) {
			throw new RuntimeException( 'Expected exactly one "Unit Tests" testsuite in phpunit.xml.' );
		}

		$suite = $suite_list->item( 0 );
		if ( ! $suite instanceof DOMElement ) {
			throw new RuntimeException( 'Invalid "Unit Tests" testsuite element in phpunit.xml.' );
		}

		$normalize = static function ( string $path ) use ( $repo_root ): string {
			$normalized = str_replace( '\\', '/', $path );
			$prefix     = rtrim( str_replace( '\\', '/', $repo_root ), '/' ) . '/';
			if ( str_starts_with( $normalized, $prefix ) ) {
				$normalized = substr( $normalized, strlen( $prefix ) );
			}
			return ltrim( $normalized, './' );
		};

		$files = array();
		foreach ( $suite->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode owns childNodes.
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			$tag   = $child->tagName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement owns tagName.
			$value = trim( $child->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode owns textContent.
			if ( '' === $value ) {
				continue;
			}
			if ( 'directory' === $tag ) {
				$suffix = $child->hasAttribute( 'suffix' ) ? $child->getAttribute( 'suffix' ) : 'Test.php';
				$dir    = $repo_root . '/' . ltrim( $value, '/' );
				if ( ! is_dir( $dir ) ) {
					throw new RuntimeException( 'Missing testsuite directory: ' . $value );
				}
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $iterator as $entry ) {
					if ( ! $entry instanceof SplFileInfo || ! $entry->isFile() ) {
						continue;
					}
					if ( '' !== $suffix && ! str_ends_with( $entry->getFilename(), $suffix ) ) {
						continue;
					}
					$files[ $normalize( $entry->getPathname() ) ] = true;
				}
			} elseif ( 'file' === $tag ) {
				$files[ $normalize( $value ) ] = true;
			}
		}

		$excludes = array();
		foreach ( $suite->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode owns childNodes.
			if ( ! $child instanceof DOMElement || 'exclude' !== $child->tagName ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement owns tagName.
				continue;
			}
			$excluded = $normalize( trim( $child->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode owns textContent.
			if ( '' !== $excluded ) {
				$excludes[] = $excluded;
			}
		}

		$result = array();
		foreach ( array_keys( $files ) as $relative ) {
			$is_excluded = false;
			foreach ( $excludes as $excluded ) {
				if ( $relative === $excluded || str_starts_with( $relative, rtrim( $excluded, '/' ) . '/' ) ) {
					$is_excluded = true;
					break;
				}
			}
			if ( ! $is_excluded ) {
				$result[] = $relative;
			}
		}

		sort( $result, SORT_STRING );
		if ( array() === $result ) {
			throw new RuntimeException( 'Discovered zero files in "Unit Tests" testsuite.' );
		}

		return $result;
	};

	// Relative duration weights (~10 units/sec) for standalone subprocess-heavy contract suites.
	// All remaining domain unit suites stay together as one cohesive cohort so shared namespace/global
	// WordPress test stubs always load in identical phpunit.xml order without cross-shard drift.
	$standalone_weights = array(
		'tests/Quality/ProductionAnalysisCoverageTest.php' => 900,
		'tests/ReleaseScriptContractTest.php'              => 520,
		'tests/Quality/StandardsCoverageTest.php'          => 200,
		'tests/Quality/CodeHealthRatchetTest.php'          => 60,
		'tests/Quality/CoreAdminBoundaryTest.php'          => 25,
		'tests/Quality/TypeContractRegressionTest.php'     => 20,
		'tests/Quality/PrematureTestRunnerExitGuardTest.php' => 15,
		'tests/Quality/TestTemporaryDirectoryIsolationTest.php' => 5,
	);

	/**
	 * Partitions all files into $shard_count disjoint buckets and self-verifies completeness.
	 *
	 * @param list<string> $all_files
	 * @return array{buckets: list<list<string>>, weights: list<int>}
	 */
	$partition_files = static function ( array $all_files, int $shard_count ) use ( $standalone_weights ): array {
		$units        = array();
		$domain_files = array();

		foreach ( $all_files as $file ) {
			if ( isset( $standalone_weights[ $file ] ) || str_starts_with( $file, 'tests/Quality/' ) ) {
				$units[] = array(
					'key'    => $file,
					'files'  => array( $file ),
					'weight' => $standalone_weights[ $file ] ?? 10,
				);
			} else {
				$domain_files[] = $file;
			}
		}

		if ( array() !== $domain_files ) {
			// Domain unit cohort (~67s combined across ~409 files -> weight 670).
			$units[] = array(
				'key'    => 'cohort:domain-unit-tests',
				'files'  => $domain_files,
				'weight' => max( 1, (int) round( count( $domain_files ) * 1.65 ) ),
			);
		}

		usort(
			$units,
			static function ( array $left, array $right ): int {
				$weight_order = $right['weight'] <=> $left['weight'];
				return 0 !== $weight_order ? $weight_order : strcmp( $left['key'], $right['key'] );
			}
		);

		$buckets = array_fill( 0, $shard_count, array() );
		$weights = array_fill( 0, $shard_count, 0 );

		foreach ( $units as $unit ) {
			$target = 0;
			for ( $candidate = 1; $candidate < $shard_count; ++$candidate ) {
				if ( $weights[ $candidate ] < $weights[ $target ] ) {
					$target = $candidate;
				}
			}
			foreach ( $unit['files'] as $file ) {
				$buckets[ $target ][] = $file;
			}
			$weights[ $target ] += $unit['weight'];
		}

		$flattened = array();
		foreach ( $buckets as &$bucket ) {
			sort( $bucket, SORT_STRING );
			foreach ( $bucket as $file ) {
				$flattened[] = $file;
			}
		}
		unset( $bucket );

		if ( count( $flattened ) !== count( $all_files ) ) {
			throw new RuntimeException( 'Shard partition size mismatch.' );
		}
		sort( $flattened, SORT_STRING );
		if ( $flattened !== $all_files ) {
			throw new RuntimeException( 'Shard partition union does not match phpunit.xml "Unit Tests".' );
		}

		return array(
			'buckets' => $buckets,
			'weights' => $weights,
		);
	};

	$parse_shard_spec = static function ( string $spec ): ?array {
		if ( 1 !== preg_match( '~\A([1-9])/([1-9])\z~D', $spec, $part ) ) {
			return null;
		}
		$index = (int) $part[1];
		$count = (int) $part[2];
		if ( $index > $count ) {
			return null;
		}
		return array( $index, $count );
	};

	try {
		if ( 1 === count( $arguments ) && str_starts_with( $arguments[0], '--verify-shards=' ) ) {
			$raw_count = substr( $arguments[0], strlen( '--verify-shards=' ) );
			if ( 1 !== preg_match( '~\A[1-9]\z~D', $raw_count ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report invalid CLI flag to STDERR.
				fwrite( STDERR, "--verify-shards requires an integer from 1 to 9.\n" );
				return 2;
			}
			$shard_count = (int) $raw_count;
			$all_files   = $discover_unit_files( $root, $config_path );
			$partition   = $partition_files( $all_files, $shard_count );
			$counts      = array_map( 'count', $partition['buckets'] );
			if ( count( $all_files ) >= $shard_count && in_array( 0, $counts, true ) ) {
				throw new RuntimeException( 'One or more shards are empty.' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit machine-readable CLI verification output.
			echo json_encode(
				array(
					'total'   => count( $all_files ),
					'shards'  => $shard_count,
					'counts'  => $counts,
					'weights' => $partition['weights'],
				),
				JSON_THROW_ON_ERROR
			) . "\n";
			return 0;
		}

		if ( 1 === count( $arguments ) && str_starts_with( $arguments[0], '--list-shard=' ) ) {
			$spec   = substr( $arguments[0], strlen( '--list-shard=' ) );
			$parsed = $parse_shard_spec( $spec );
			if ( null === $parsed ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report invalid CLI flag to STDERR.
				fwrite( STDERR, "--list-shard must be N/M with 1 <= N <= M <= 9.\n" );
				return 2;
			}
			list( $shard_number, $shard_count ) = $parsed;
			$all_files                          = $discover_unit_files( $root, $config_path );
			$partition                          = $partition_files( $all_files, $shard_count );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit machine-readable shard file list.
			echo json_encode( $partition['buckets'][ $shard_number - 1 ], JSON_THROW_ON_ERROR ) . "\n";
			return 0;
		}

		if ( array() !== $arguments && ( str_starts_with( $arguments[0], '--verify-shards=' ) || str_starts_with( $arguments[0], '--list-shard=' ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report unexpected extra arguments on inspection flags to STDERR.
			fwrite( STDERR, "Usage: php scripts/phpunit-unit-shard.php [--verify-shards=M | --list-shard=N/M | -- <phpunit-args>...]\n" );
			return 2;
		}

		if ( array() !== $arguments && '--' === $arguments[0] ) {
			array_shift( $arguments );
		}

		$shard = getenv( 'PHPUNIT_UNIT_SHARD' );
		$shard = false === $shard || '' === $shard ? '1/1' : $shard;

		$parsed = $parse_shard_spec( $shard );
		if ( null === $parsed ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report invalid env var configuration to STDERR.
			fwrite( STDERR, "PHPUNIT_UNIT_SHARD must be N/M with 1 <= N <= M <= 9.\n" );
			return 2;
		}

		list( $shard_number, $shard_count ) = $parsed;
		$command                            = array(
			PHP_BINARY,
			'-d',
			'memory_limit=-1',
			$root . '/vendor/bin/phpunit',
			'--configuration',
			'phpunit.xml',
		);

		if ( 1 === $shard_count ) {
			$command[] = '--testsuite';
			$command[] = 'Unit Tests';
			$command[] = '--fail-on-phpunit-deprecation';
			foreach ( $arguments as $argument ) {
				$command[] = $argument;
			}
		} else {
			$all_files      = $discover_unit_files( $root, $config_path );
			$partition      = $partition_files( $all_files, $shard_count );
			$selected_files = $partition['buckets'][ $shard_number - 1 ];
			if ( array() === $selected_files ) {
				throw new RuntimeException( sprintf( 'Shard %s resolved to zero test files.', $shard ) );
			}
			$selected_weight = $partition['weights'][ $shard_number - 1 ];
			$total_weight    = array_sum( $partition['weights'] );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain CLI progress header, not HTML.
			printf( "PHPUnit Unit Tests shard %s: %d of %d files (weight %d of %d).\n", $shard, count( $selected_files ), count( $all_files ), $selected_weight, $total_weight );
			$command[] = '--fail-on-phpunit-deprecation';
			foreach ( $arguments as $argument ) {
				$command[] = $argument;
			}
			foreach ( $selected_files as $file ) {
				$command[] = $file;
			}
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute PHPUnit directly without shell interpolation.
		$process = proc_open(
			$command,
			array(
				0 => STDIN,
				1 => STDOUT,
				2 => STDERR,
			),
			$pipes,
			$root
		);
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Failed to launch PHPUnit subprocess.' );
		}

		return proc_close( $process );
	} catch ( Throwable $exception ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report fatal shard-runner errors to STDERR.
		fwrite( STDERR, $exception->getMessage() . "\n" );
		return 2;
	}
} )();

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Integer exit code only; emits no response body.
exit( $ran_booster_phpunit_shard_status );
