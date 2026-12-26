<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\UpdaterSupport\V1\FailureText;

/**
 * Core applies the shared ran-updater-support screener at every failure-text sink.
 * Exhaustive FailureText::display(), strict(), and identifier() corpus checks live in
 * rocketsarenostalgic/updater-support; these tests prove Core's sinks delegate cleanly
 * to FailureText and enforce each sink's byte bound.
 */
#[CoversClass( ProviderDiagnosticResult::class )]
#[CoversClass( InvalidCredentialInput::class )]
#[CoversClass( RepositoryWebhookOperationResult::class )]
final class FailureTextShapeScreenTest extends TestCase {

	/** @return array<string, array<string, string>> */
	private static function corpus(): array {
		/** @var array<string, array<string, string>> $corpus */
		$corpus = require dirname( __DIR__ ) . '/fixtures/failure-text-vectors.php';

		return $corpus;
	}

	/** @return array<string, array{string}> */
	private static function labelled( string $group ): array {
		$rows = array();
		foreach ( self::corpus()[ $group ] as $label => $text ) {
			$rows[ $label ] = array( $text );
		}

		return $rows;
	}

	/** @return array<string, array{string}> */
	public static function hostile(): array {
		return self::labelled( 'hostile' );
	}

	/** @return array<string, array{string}> */
	public static function benign(): array {
		return self::labelled( 'benign' );
	}

	public function test_the_shared_corpus_is_present_and_every_group_is_populated(): void {
		$corpus = self::corpus();
		foreach ( array( 'hostile', 'strict_only', 'display_only', 'benign', 'identifiers', 'not_identifiers' ) as $group ) {
			self::assertNotSame( array(), $corpus[ $group ] ?? array(), $group );
		}
		foreach ( $corpus['hostile'] as $label => $text ) {
			self::assertNull( FailureText::display( $text, 512 ), 'hostile display: ' . $label );
			self::assertNull( FailureText::strict( $text, 512 ), 'hostile strict: ' . $label );
		}
		foreach ( $corpus['strict_only'] as $label => $text ) {
			self::assertSame( $text, FailureText::display( $text, 512 ), 'strict_only display: ' . $label );
			self::assertNull( FailureText::strict( $text, 512 ), 'strict_only strict: ' . $label );
		}
		foreach ( $corpus['identifiers'] as $label => $id ) {
			self::assertSame( $id, FailureText::identifier( $id ), 'identifier: ' . $label );
		}
		foreach ( $corpus['not_identifiers'] as $label => $id ) {
			self::assertNull( FailureText::identifier( $id ), 'not_identifier: ' . $label );
		}
	}

	#[DataProvider( 'hostile' )]
	public function test_every_hostile_entry_is_rejected_by_the_diagnostic_result_message_and_remediation( string $text ): void {
		foreach ( array( array( $text, 'Retry later.' ), array( 'Retry later.', $text ) ) as $pair ) {
			$rejected = false;
			try {
				new ProviderDiagnosticResult( 'fail', 'x', $pair[0], $pair[1] );
			} catch ( InvalidArgumentException ) {
				$rejected = true;
			}
			self::assertTrue( $rejected, 'Hostile text was accepted by ProviderDiagnosticResult.' );
		}
	}

	#[DataProvider( 'hostile' )]
	public function test_every_hostile_entry_is_replaced_in_a_credential_input_failure( string $text ): void {
		$failure = new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, $text );

		self::assertNotSame( $text, $failure->getMessage() );
		self::assertNotSame( '', $failure->getMessage() );
	}

	#[DataProvider( 'hostile' )]
	public function test_every_hostile_entry_is_dropped_from_webhook_remediation_without_losing_the_result( string $text ): void {
		$configuration = array(
			'endpoint'     => 'matched',
			'events'       => 'matched',
			'content_type' => 'matched',
			'active'       => 'matched',
		);
		try {
			$operation = new RepositoryWebhookOperationResult( 'succeeded', 'configured_pending_delivery', '2026-08-02T20:00:00Z', '77', $configuration, 'configured_pending_delivery', $text );
		} catch ( InvalidArgumentException ) {
			// Empty, over-long and control-character text is a structural failure of the result, not guidance to drop.
			self::assertTrue( '' === $text || strlen( $text ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $text ) );

			return;
		}

		self::assertSame( '', $operation->to_array()['remediation'] );
		self::assertSame( 'configured_pending_delivery', $operation->to_array()['code'], 'The confirmed operation facts survive.' );
	}

	public function test_a_result_with_screened_out_guidance_can_be_copied_without_losing_its_facts(): void {
		$configuration = array(
			'endpoint'     => 'matched',
			'events'       => 'matched',
			'content_type' => 'matched',
			'active'       => 'matched',
		);
		$result        = new RepositoryWebhookOperationResult( 'succeeded', 'configured_pending_delivery', '2026-08-02T20:00:00Z', '77', $configuration, 'configured_pending_delivery', 'See https://example.test/help?token=abc for guidance.' );
		$partial       = $result->as_partial( 'operation_lock_release_failed', 'Retry later.' )->to_array();
		self::assertSame( 'Retry later.', $partial['remediation'] );
		self::assertSame( '', $result->to_array()['remediation'] );
		self::assertSame( 'configured_pending_delivery', $result->to_array()['code'] );
	}

	#[DataProvider( 'benign' )]
	public function test_benign_entries_are_accepted_by_the_diagnostic_result_within_the_sink_bound( string $text ): void {
		if ( strlen( $text ) > 512 ) {
			$this->assert_over_length_rejected_by_sinks( $text );

			return;
		}
		self::assertSame( $text, ( new ProviderDiagnosticResult( 'pass', 'x', $text, 'No action required.' ) )->message );
	}

	public function test_curated_provider_guidance_remains_accepted(): void {
		foreach ( array( 'Check repository access, then retry.', 'Check the token permissions and organisation approval.', 'The secret or password may have expired; update it.' ) as $text ) {
			self::assertSame( $text, FailureText::display( $text, 512 ) );
			self::assertSame( $text, ( new ProviderDiagnosticResult( 'fail', 'x', $text, $text ) )->remediation );
		}
	}

	public function test_text_longer_than_the_sink_bound_is_not_accepted_by_a_validating_sink(): void {
		$at_limit   = str_repeat( 'Plain prose. ', 39 ) . 'Ok ok';
		$over_limit = $at_limit . '.';

		self::assertSame( 512, strlen( $at_limit ) );
		self::assertSame( 513, strlen( $over_limit ) );
		self::assertSame( $at_limit, FailureText::display( $at_limit, 512 ) );
		self::assertSame( $at_limit, FailureText::strict( $at_limit, 512 ) );
		self::assertSame( $over_limit, FailureText::display( $over_limit, FailureText::MAX_INPUT_LENGTH ), 'The 513-byte fixture must pass shape screening so only the 512-byte sink limit rejects it.' );
		self::assertSame( $over_limit, FailureText::strict( $over_limit, FailureText::MAX_INPUT_LENGTH ), 'The 513-byte fixture must pass strict shape screening so only the 512-byte sink limit rejects it.' );

		$diagnostic = new ProviderDiagnosticResult( 'pass', 'x', $at_limit, $at_limit );
		self::assertSame( $at_limit, $diagnostic->message );
		self::assertSame( $at_limit, $diagnostic->remediation );

		$credential = new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, $at_limit );
		self::assertSame( $at_limit, $credential->getMessage() );

		$configuration      = array(
			'endpoint'     => 'matched',
			'events'       => 'matched',
			'content_type' => 'matched',
			'active'       => 'matched',
		);
		$webhook_at_limit   = str_repeat( 'Plain prose. ', 19 ) . 'Ok fine.';
		$webhook_over_limit = $webhook_at_limit . '.';
		self::assertSame( RepositoryWebhookOperationResult::MAX_REMEDIATION_BYTES, strlen( $webhook_at_limit ) );
		$webhook = new RepositoryWebhookOperationResult( 'succeeded', 'configured_pending_delivery', '2026-08-02T20:00:00Z', '77', $configuration, 'configured_pending_delivery', $webhook_at_limit );
		self::assertSame( $webhook_at_limit, $webhook->to_array()['remediation'] );

		$webhook_rejected = false;
		try {
			new RepositoryWebhookOperationResult( 'succeeded', 'configured_pending_delivery', '2026-08-02T20:00:00Z', '77', $configuration, 'configured_pending_delivery', $webhook_over_limit );
		} catch ( InvalidArgumentException ) {
			$webhook_rejected = true;
		}
		self::assertTrue( $webhook_rejected, '256-byte remediation must be rejected by RepositoryWebhookOperationResult.' );

		$this->assert_over_length_rejected_by_sinks( $over_limit );
	}

	public function test_surrounding_spaces_are_not_a_valid_message(): void {
		$this->expectException( InvalidArgumentException::class );

		new ProviderDiagnosticResult( 'fail', 'x', ' Retry later. ', 'Retry later.' );
	}

	private function assert_over_length_rejected_by_sinks( string $text ): void {
		self::assertGreaterThan( 512, strlen( $text ) );
		foreach ( array( array( $text, 'Retry later.' ), array( 'Retry later.', $text ) ) as $pair ) {
			$rejected = false;
			try {
				new ProviderDiagnosticResult( 'fail', 'x', $pair[0], $pair[1] );
			} catch ( InvalidArgumentException ) {
				$rejected = true;
			}
			self::assertTrue( $rejected, 'Over-length text was accepted by ProviderDiagnosticResult.' );
		}

		$failure = new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, $text );
		self::assertSame( 'The secret does not have the expected format. Check it and try again.', $failure->getMessage() );

		$configuration = array(
			'endpoint'     => 'matched',
			'events'       => 'matched',
			'content_type' => 'matched',
			'active'       => 'matched',
		);
		$rejected      = false;
		try {
			new RepositoryWebhookOperationResult( 'succeeded', 'configured_pending_delivery', '2026-08-02T20:00:00Z', '77', $configuration, 'configured_pending_delivery', $text );
		} catch ( InvalidArgumentException ) {
			$rejected = true;
		}
		self::assertTrue( $rejected, 'Over-length remediation was accepted by RepositoryWebhookOperationResult.' );
	}
}
