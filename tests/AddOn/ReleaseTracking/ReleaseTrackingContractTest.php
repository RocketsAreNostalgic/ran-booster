<?php

declare(strict_types=1);

namespace RAN\Tests\AddOn\ReleaseTracking;

use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Tests\AddOn\TempFixtureFiles;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

final class ReleaseTrackingContractTest extends TestCase {
	use AssertsExceptions;

	public function test_core_checks_the_elected_release_version_before_using_it(): void {
		$root    = dirname( __DIR__, 3 );
		$callers = array();
		$parser  = ( new ParserFactory() )->createForHostVersion();
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/RAN', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = TempFixtureFiles::read_file( $file->getPathname() );
			if ( false === stripos( $source, 'ReleaseVersion' ) ) {
				continue;
			}
			$callers[] = $file->getPathname();
			$nodes     = ( new NodeTraverser( new NameResolver() ) )->traverse( $parser->parse( $source ) ?? array() );
			foreach ( ( new NodeFinder() )->findInstanceOf( $nodes, Node\Expr\FuncCall::class ) as $call ) {
				if ( ! $call->name instanceof Node\Name || 'class_exists' !== strtolower( $call->name->toString() ) ) {
					continue;
				}
				$target = $call->getArg( 'class', 0 )?->value;
				if ( ! $target instanceof Node\Expr\ClassConstFetch || ! $target->class instanceof Node\Name || 0 !== strcasecmp( ReleaseVersion::class, $target->class->toString() ) ) {
					continue;
				}
				$autoload = $call->getArg( 'autoload', 1 )?->value;
				$location = $file->getPathname() . ':' . $call->getStartLine();
				self::assertInstanceOf( Node\Expr\ConstFetch::class, $autoload, $location );
				self::assertSame( 'false', strtolower( $autoload->name->toString() ), $location );
			}
		}
		self::assertNotEmpty( $callers );

		// Analyse the actual callers with the runtime class absent. The unguarded control must be the only diagnostic.
		$directory     = sys_get_temp_dir();
		$config        = $directory . '/release-version.neon';
		$control       = $directory . '/unguarded-release-version.php';
		$neon_root     = str_replace( "'", "''", $root );
		$neon_temp_dir = str_replace( "'", "''", $directory );
		$profile       = <<<NEON
			includes:
			    - '$neon_root/phpstan.neon'
			parameters:
			    level: 0
			    tmpDir: '$neon_temp_dir/release-version-cache'
			    excludePaths:
			        analyseAndScan:
			            - '$neon_root/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php'
			NEON;
		TempFixtureFiles::write_file( $config, $profile );
		TempFixtureFiles::write_file( $control, '<?php return \\' . ReleaseVersion::class . '::RELATIONSHIP_NEWER;' );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Only the locked local analyzer can check that a guard covers the actual control flow.
		$process = proc_open(
			array( PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '-c', $config, '--no-progress', '--memory-limit=2G', '--error-format=json', $control, ...$callers ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', $directory . '/release-version-analysis.stderr', 'w' ),
			),
			$pipes,
			$root
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the child analyzer's stdout before reading its exit status.
		fclose( $pipes[1] );
		self::assertIsString( $output );
		self::assertSame( 1, proc_close( $process ), $output );
		$report = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( array(), $report['errors'], $output );
		self::assertSame( array( $control ), array_keys( $report['files'] ), $output );
		self::assertSame( array( 'class.notFound' ), array_column( $report['files'][ $control ]['messages'], 'identifier' ), $output );
	}

	public function test_status_exposes_bounded_display_values_and_validates_provider_identity_bounds(): void {
		$status = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'release_asset',
			4,
			'123456789',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'http://git.example.test/owner/example' ),
			null,
			'example',
			'1.0.0',
			'1.1.0',
			true,
			'2026-07-24T20:00:00+00:00',
			'',
			'',
			'prerelease'
		);

		self::assertSame(
			array( 'example/example.php', 'release_asset', 4, '123456789', 'prerelease', 'example', true, true, 'http://git.example.test/owner/example' ),
			array(
				$status->identifier(),
				$status->source(),
				$status->source_revision(),
				$status->provider_repository_id(),
				$status->channel(),
				$status->package_root(),
				$status->eligible(),
				$status->update_available(),
				$status->eligibility()->expected_update_uri(),
			)
		);

		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): ReleaseTrackingStatus => new ReleaseTrackingStatus(
				'plugin',
				'example/example.php',
				'branch',
				1,
				str_repeat( 'a', 192 ),
				'manual',
				new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE )
			)
		);
	}

	public function test_preflight_validates_artifact_identity_and_sha256_bounds(): void {
		$valid = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example', artifact_identity: str_repeat( 'a', 191 ), artifact_sha256: str_repeat( 'f', 64 ) );
		self::assertSame( str_repeat( 'a', 191 ), $valid->artifact_identity );
		self::assertSame( str_repeat( 'f', 64 ), $valid->artifact_sha256 );

		foreach ( array(
			array( str_repeat( 'a', 192 ), '' ),
			array( '   ', '' ),
			array( str_repeat( ' ', 190 ) . 'a ', '' ),
			array( "asset\n1", '' ),
			array( 'asset-1', str_repeat( 'A', 64 ) ),
			array( 'asset-1', str_repeat( 'a', 63 ) ),
			array( 'asset-1', 'sha256:' . str_repeat( 'a', 64 ) ),
		) as [ $identity, $sha256 ] ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn (): ReleaseTrackingPreflight => new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example', artifact_identity: $identity, artifact_sha256: $sha256 ),
				'Expected invalid preflight artifact fields to throw.'
			);
		}
	}

	public function test_result_provides_stable_success_and_failure_notices(): void {
		$message = 'Package settings changed after this browser page was opened. Refresh this browser page, review the current settings, then try again.';
		$success = ReleaseTrackingResult::succeeded( 'release_enabled', 'Release tracking enabled' );
		$failure = ReleaseTrackingResult::failed( 'source_changed', $message, check_reason: 'source_changed' );

		self::assertSame( array( true, 'release_enabled' ), array( $success->successful(), $success->code() ) );
		self::assertSame( array( false, 'source_changed', $message ), array( $failure->successful(), $failure->check_reason(), $failure->message() ) );
	}

	#[TestWith( array( "source_changed\n", 'check_failed' ) )]
	#[TestWith( array( 'source_changed', "check_failed\n" ) )]
	public function test_result_rejects_trailing_newlines( string $code, string $check_reason ): void {
		self::assert_throws( InvalidArgumentException::class, static fn (): ReleaseTrackingResult => ReleaseTrackingResult::failed( $code, 'Refresh settings.', check_reason: $check_reason ) );
	}
}
