<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use ReflectionMethod;
use ZipArchive;

final class ReleaseSwitchProofAttestationTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_archive_bytes_match_requires_non_false_string_reads(): void {
		define( 'RAN_BOOSTER_RELEASE_SWITCH_PROOF_LIBRARY_ONLY', true );
		require_once __DIR__ . '/native-release-install-proof/ReleaseSwitchProof.php';

		$directory = sys_get_temp_dir() . '/ran-release-attest-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary directory owned by this test.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$zip_path  = $directory . '/core.zip';
		$file_path = $directory . '/present.php';

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write fixture bytes owned by this test.
			self::assertNotFalse( file_put_contents( $file_path, "<?php\nreturn 1;\n" ) );
			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( 'ran-booster/present.php', "<?php\nreturn 1;\n" ) );
			self::assertTrue( $zip->addFromString( 'ran-booster/other.php', "<?php\nreturn 2;\n" ) );
			self::assertTrue( $zip->close() );

			$reader = new ZipArchive();
			self::assertTrue( $reader->open( $zip_path, ZipArchive::RDONLY ) );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture file bytes for attestation comparison.
				$present_bytes = file_get_contents( $file_path );
				$entry_bytes   = $reader->getFromName( 'ran-booster/present.php' );
				$other_bytes   = $reader->getFromName( 'ran-booster/other.php' );
				$missing_entry = $reader->getFromName( 'ran-booster/missing.php' );

				self::assertTrue( \RAN_Booster_ReleaseSwitchProof::archive_bytes_match( $entry_bytes, $present_bytes ) );
				self::assertFalse( \RAN_Booster_ReleaseSwitchProof::archive_bytes_match( $other_bytes, $present_bytes ) );
				self::assertFalse( \RAN_Booster_ReleaseSwitchProof::archive_bytes_match( $missing_entry, $present_bytes ) );
				self::assertFalse( \RAN_Booster_ReleaseSwitchProof::archive_bytes_match( $entry_bytes, false ) );
				self::assertFalse( \RAN_Booster_ReleaseSwitchProof::archive_bytes_match( $missing_entry, false ) );
			} finally {
				$reader->close();
			}
		} finally {
			foreach ( array( $file_path, $zip_path ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture files owned by this test.
					unlink( $path );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove temporary directory owned by this test.
				rmdir( $directory );
			}
		}
	}

	/**
	 * Verify installed-runtime proof scripts call the current internal release facade
	 * signatures and never shift a removed wp_create_nonce() argument into optional
	 * target-identifier parameters.
	 */
	public function test_installed_release_proofs_match_current_facade_signatures_without_shifted_nonces(): void {
		$root    = dirname( __DIR__, 2 );
		$parser  = ( new ParserFactory() )->createForNewestSupportedVersion();
		$finder  = new NodeFinder();
		$facades = array(
			NativeProspectiveReleaseFacade::class    => NativeProspectiveReleaseFacade::class,
			NativeReleaseTrackingFacade::class       => NativeReleaseTrackingFacade::class,
			ProspectiveReleaseCandidateReader::class => ProspectiveReleaseCandidateReader::class,
		);
		$files   = array(
			'tests/WordPress/native-release-install-proof/ReleaseSwitchProof.php' => array(
				'fresh_start' => array(
					NativeProspectiveReleaseFacade::class . '::inspect' => 5,
					NativeProspectiveReleaseFacade::class . '::install' => 6,
				),
				'readback'    => array(
					NativeReleaseTrackingFacade::class . '::refresh' => 3,
				),
			),
			'tests/WordPress/public-release-installed-smoke.php'                  => array(
				'<top>' => array(
					ProspectiveReleaseCandidateReader::class . '::read' => 3,
					NativeProspectiveReleaseFacade::class . '::inspect' => 5,
					NativeProspectiveReleaseFacade::class . '::install' => 6,
				),
			),
			'tests/WordPress/release-capability-installed-smoke.php'              => array(
				'<top>' => array(
					ProspectiveReleaseCandidateReader::class . '::read' => 3,
					NativeProspectiveReleaseFacade::class . '::inspect' => 5,
					NativeProspectiveReleaseFacade::class . '::install' => 6,
				),
			),
			'tests/Integration/phase-4.4-core-disposable-harness.php'             => array(
				'ran_booster_phase44_prospective' => array(
					ProspectiveReleaseCandidateReader::class . '::read' => 3,
					NativeProspectiveReleaseFacade::class . '::inspect' => 5,
					NativeProspectiveReleaseFacade::class . '::install' => 6,
				),
			),
			'tests/WordPress/core-published-adoption-proof.php'                   => array(
				'<top>' => array(
					NativeProspectiveReleaseFacade::class . '::nonce_action' => 2,
					NativeReleaseTrackingFacade::class . '::nonce_action'    => 5,
				),
			),
		);

		foreach ( $files as $relative => $expected_scopes ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Parse local installed-runtime proof source under test.
			$source = file_get_contents( $root . '/' . $relative );
			self::assertIsString( $source, $relative );
			$ast = $parser->parse( $source );
			self::assertIsArray( $ast, $relative );

			$traverser = new NodeTraverser();
			$traverser->addVisitor( new NameResolver() );
			$ast = $traverser->traverse( $ast );

			$top_stmts = array_values(
				array_filter(
					$ast,
					static fn ( Node $stmt ): bool => ! $stmt instanceof Node\Stmt\ClassLike && ! $stmt instanceof Node\Stmt\Function_
				)
			);
			$scopes    = array( '<top>' => $top_stmts );
			foreach ( $finder->findInstanceOf( $ast, Node\Stmt\ClassMethod::class ) as $method ) {
				$scopes[ $method->name->toString() ] = $method->stmts ?? array();
			}
			foreach ( $finder->findInstanceOf( $ast, Node\Stmt\Function_::class ) as $function ) {
				$scopes[ $function->name->toString() ] = $function->stmts;
			}

			$observed = array();
			foreach ( $scopes as $scope_name => $stmts ) {
				$bindings = array();
				foreach ( $finder->findInstanceOf( $stmts, Node\Expr\Assign::class ) as $assign ) {
					if ( ! $assign->var instanceof Node\Expr\Variable || ! is_string( $assign->var->name ) ) {
						continue;
					}
					$resolved = self::resolved_facade_class( $assign->expr, $facades );
					if ( null !== $resolved ) {
						$bindings[ $assign->var->name ] = $resolved;
					}
				}
				if ( array() === $bindings ) {
					continue;
				}
				foreach ( $finder->findInstanceOf( $stmts, Node\Expr\MethodCall::class ) as $call ) {
					if ( ! $call->var instanceof Node\Expr\Variable
						|| ! is_string( $call->var->name )
						|| ! isset( $bindings[ $call->var->name ] )
						|| ! $call->name instanceof Node\Identifier ) {
						continue;
					}
					$class      = $bindings[ $call->var->name ];
					$method     = $call->name->toString();
					$reflection = new ReflectionMethod( $class, $method );
					$arg_count  = count( $call->args );
					$label      = sprintf( '%s (%s): %s::%s()', $relative, $scope_name, $class, $method );

					self::assertGreaterThanOrEqual( $reflection->getNumberOfRequiredParameters(), $arg_count, $label );
					self::assertLessThanOrEqual( $reflection->getNumberOfParameters(), $arg_count, $label );

					if ( 'nonce_action' !== $method ) {
						foreach ( $call->args as $argument ) {
							if ( ! $argument instanceof Node\Arg ) {
								continue;
							}
							self::assertFalse( self::contains_nonce_argument( $finder, $argument->value ), 'Stale nonce passed to ' . $label );
						}
					}

					$observed[ $scope_name ][ $class . '::' . $method ] = $arg_count;
				}
			}

			foreach ( $expected_scopes as $scope_name => $expected_calls ) {
				foreach ( $expected_calls as $signature => $expected_args ) {
					self::assertSame(
						$expected_args,
						$observed[ $scope_name ][ $signature ] ?? null,
						sprintf( '%s (%s) must call %s with %d arguments.', $relative, $scope_name, $signature, $expected_args )
					);
				}
			}
		}
	}

	/**
	 * @param array<string, class-string> $facades
	 * @return class-string|null
	 */
	private static function resolved_facade_class( Node\Expr $expr, array $facades ): ?string {
		if ( ! $expr instanceof Node\Expr\MethodCall
			|| ! $expr->name instanceof Node\Identifier
			|| ! in_array( $expr->name->toString(), array( 'make', 'service' ), true )
			|| 1 !== count( $expr->args )
			|| ! $expr->args[0] instanceof Node\Arg
			|| ! $expr->args[0]->value instanceof Node\Expr\ClassConstFetch
			|| ! $expr->args[0]->value->class instanceof Node\Name ) {
			return null;
		}

		return $facades[ $expr->args[0]->value->class->toString() ] ?? null;
	}

	private static function contains_nonce_argument( NodeFinder $finder, Node\Expr $expr ): bool {
		if ( $expr instanceof Node\Expr\Variable && 'nonce' === $expr->name ) {
			return true;
		}
		foreach ( $finder->findInstanceOf( array( $expr ), Node\Expr\FuncCall::class ) as $func ) {
			if ( $func->name instanceof Node\Name && 'wp_create_nonce' === $func->name->toString() ) {
				return true;
			}
		}

		return false;
	}
}
