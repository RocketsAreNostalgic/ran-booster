<?php
/**
 * Unit tests for AdmittedBranchHostAdapter archive validation and staging failure outcome mapping.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\DeploymentOutcome;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RuntimeException;

#[CoversClass( BranchArchiveTransfer::class )]
final class AdmittedBranchValidatorOutcomesTest extends TestCase {

	public function test_every_mapped_reason_is_a_valid_failure_reason_and_deployment_outcome(): void {
		foreach ( BranchArchiveTransfer::REASON_OUTCOMES as $reason => $outcome ) {
			self::assertInstanceOf( FailureReason::class, FailureReason::tryFrom( $reason ), $reason . ' must be a valid FailureReason.' );
			self::assertSame( $outcome, DeploymentOutcome::from_code( $outcome )->get_code(), $outcome );
		}
	}

	public function test_mapping_is_exact(): void {
		self::assertSame(
			array(
				FailureReason::ZIP_UNAVAILABLE->value      => 'deployment_zip_extension_missing',
				FailureReason::ZIP_INVALID->value          => 'archive_zip_invalid',
				FailureReason::ENTRY_LIMIT->value          => 'archive_entry_limit',
				FailureReason::ENTRY_INVALID->value        => 'archive_entry_invalid',
				FailureReason::PATH_UNSAFE->value          => 'archive_path_unsafe',
				FailureReason::PATH_COLLISION->value       => 'archive_path_collision',
				FailureReason::LAYOUT_INVALID->value       => 'archive_layout_invalid',
				FailureReason::ENTRY_UNSUPPORTED->value    => 'archive_entry_unsupported',
				FailureReason::ENTRY_ENCRYPTED->value      => 'archive_encrypted',
				FailureReason::COMPRESSED_TOO_LARGE->value => 'archive_compressed_too_large',
				FailureReason::EXPANDED_TOO_LARGE->value   => 'archive_expanded_too_large',
				FailureReason::ARCHIVE_CORRUPT->value      => 'archive_zip_invalid',
				FailureReason::SUBDIRECTORY_MISSING->value => 'package_subdirectory_missing',
				FailureReason::PACKAGE_DIR_MISSING->value  => 'archive_layout_invalid',
				FailureReason::IDENTITY_MISMATCH->value    => 'package_identity_mismatch',
				FailureReason::HEADER_MISSING->value       => 'package_header_missing',
				FailureReason::HEADER_UNREADABLE->value    => 'package_header_unreadable',
				FailureReason::VERSION_MISSING->value      => 'package_version_missing',
				FailureReason::VERSION_INVALID->value      => 'package_version_invalid',
				FailureReason::COMPAT_INVALID->value       => 'package_compatibility_invalid',
				FailureReason::REQUIRES_NEWER_PHP->value   => 'package_requires_newer_php',
				FailureReason::REQUIRES_NEWER_WP->value    => 'package_requires_newer_wordpress',
				FailureReason::PLUGIN_MISSING->value       => 'package_plugin_missing',
				FailureReason::THEME_MISSING->value        => 'package_theme_missing',
				FailureReason::MULTIPLE_PLUGINS->value     => 'package_multiple_plugins',
				FailureReason::PACKAGE_TYPE_MISMATCH->value => 'package_type_mismatch',
				FailureReason::ARCHIVE_PREPARE_FAILED->value => 'archive_temporary_file_failed',
				FailureReason::ARCHIVE_CUSTODY_CHANGED->value => 'archive_integrity_failed',
				FailureReason::CLEANUP_ALSO_FAILED->value  => 'archive_cleanup_failed',
			),
			BranchArchiveTransfer::REASON_OUTCOMES
		);
	}

	public function test_failures_resolve_to_mapped_cleanup_or_generic_outcomes(): void {
		self::assertSame( 'archive_cleanup_failed', BranchArchiveTransfer::archive_failure_outcome( new TemporaryArchiveException( 'cleanup_failed', new RuntimeException( 'primary' ) ) ) );
		self::assertSame( 'archive_cleanup_failed', BranchArchiveTransfer::archive_failure_outcome( new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, Outcome::ARCHIVE_INTEGRITY_FAILED ) ) );
		self::assertSame( 'archive_cleanup_failed', BranchArchiveTransfer::archive_failure_outcome( ( new BranchFailure( 'zip', FailureReason::ZIP_INVALID, Outcome::ARCHIVE_INTEGRITY_FAILED ) )->with_cleanup_failed() ) );
		self::assertSame( 'archive_temporary_file_failed', BranchArchiveTransfer::archive_failure_outcome( new TemporaryArchiveException( 'allocation_failed' ) ) );
		self::assertSame( 'archive_temporary_file_failed', BranchArchiveTransfer::archive_failure_outcome( new BranchFailure( 'prepare', FailureReason::ARCHIVE_PREPARE_FAILED ) ) );
		self::assertSame( 'archive_compressed_too_large', BranchArchiveTransfer::archive_failure_outcome( new TemporaryArchiveException( 'archive_size_exceeded' ) ) );
		self::assertSame( 'archive_integrity_failed', BranchArchiveTransfer::archive_failure_outcome( new TemporaryArchiveException( 'digest_mismatch' ) ) );
		self::assertSame( 'archive_integrity_failed', BranchArchiveTransfer::archive_failure_outcome( new RuntimeException( 'unrelated failure with cause', 0, new RuntimeException( 'inner' ) ) ) );
		self::assertSame( 'archive_zip_invalid', BranchArchiveTransfer::archive_failure_outcome( new BranchFailure( 'zip', FailureReason::ZIP_INVALID ) ) );
		self::assertSame( 'archive_integrity_failed', BranchArchiveTransfer::archive_failure_outcome( new \LogicException( 'x' ) ) );
	}
}
