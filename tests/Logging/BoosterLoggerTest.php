<?php
/**
 * Unit tests for BoosterLogger redaction, screening, carrier logging, HTTP error classification, and support-report projection.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Logging;

// Direct local filesystem operations inspect the bounded capture under test.

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';


#[CoversClass( BoosterLogger::class )]
final class BoosterLoggerTest extends TestCase {

	private string $directory;
	private TemporaryDebugCapture $capture;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/ran-booster-logger-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $this->directory, 0700 ) );

		$this->capture = new TemporaryDebugCapture(
			$this->directory . '/secrets.json',
			static fn(): int => strtotime( '2026-07-23T12:00:00Z' )
		);
		$this->capture->start();
		BoosterLogger::configure_capture( $this->capture );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );

		foreach (
			array(
				$this->directory . '/ran-booster-debug.php',
				$this->directory . '/ran-booster-debug.php.lock',
				$this->directory . '/wordpress-debug.log',
			) as $path
		) {
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $path );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $this->directory );
		}
	}

	public function test_capture_works_without_word_press_debug_logging_and_uses_only_safe_one_line_context(): void {
		self::assertFalse( defined( 'WP_DEBUG_LOG' ) );

		$logged = BoosterLogger::log(
			"deployment\nstarted",
			array(
				'attempt_id' => "attempt-\r\n1",
				'step'       => 'download',
				'token'      => 'sentinel-secret-token',
				'headers'    => array( 'Authorization' => 'sentinel-authorization' ),
			)
		);
		self::assertTrue( $logged );

		$entries = $this->capture->snapshot()['entries'];
		self::assertCount( 1, $entries );
		self::assertSame(
			'[ran-booster] deployment started {"attempt_id":"attempt- 1","step":"download"}',
			$entries[0]['line']
		);
		self::assertStringNotContainsString( 'sentinel-secret-token', $entries[0]['line'] );
		self::assertStringNotContainsString( 'sentinel-authorization', $entries[0]['line'] );
		self::assertStringNotContainsString( "\n", $entries[0]['line'] );
	}

	public function test_exception_messages_and_traces_never_enter_the_capture(): void {
		$exception = new RuntimeException( 'sentinel-raw-exception-secret', 73 );

		BoosterLogger::log_exception(
			'deployment failed',
			$exception,
			array(
				'correlation_id' => str_repeat( 'a', 32 ),
				'diagnostic_id'  => 'ran_booster_manual_action_failed',
				'reference'      => 'ignored-generic-reference',
				'step'           => 'deploy',
				'source'         => 'manual',
			)
		);

		$line = $this->capture->snapshot()['entries'][0]['line'];
		self::assertSame(
			'[ran-booster] deployment failed {"correlation_id":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","diagnostic_id":"ran_booster_manual_action_failed","step":"deploy","source":"manual","exception_class":"RuntimeException","exception_code":"73"}',
			$line
		);
		self::assertStringNotContainsString( 'sentinel-raw-exception-secret', $line );
		self::assertStringNotContainsString( 'ignored-generic-reference', $line );
		self::assertStringNotContainsString( __FILE__, $line );
	}

	public function test_database_failures_emit_their_closed_reason_and_drop_unlisted_values(): void {
		$compatibility_reasons = array(
			'capability_probe_failed',
			'database_drop_in',
			'database_unavailable',
			'innodb_unavailable',
			'unknown_server',
			'unsupported_version',
		);
		$lifecycle_reasons     = array(
			'incompatible_schema',
			'malformed_schema_version',
			'newer_schema',
			'schema_identity_failed',
			'schema_operation_failed',
			'schema_read_failed',
			'schema_verification_failed',
			'unknown_schema_version',
			'unsupported_old_schema',
			'version_verification_failed',
			'version_write_failed',
			'wrong_storage_engine',
		);

		foreach ( $compatibility_reasons as $reason ) {
			BoosterLogger::log_exception(
				'plugin activation database unsupported',
				new DatabaseCompatibilityFailure( $reason ),
				array( 'step' => 'plugin_activation' )
			);
			self::assertSame(
				'[ran-booster] plugin activation database unsupported {"step":"plugin_activation","exception_class":"RAN\\\\Storage\\\\DatabaseCompatibilityFailure","exception_code":"0","reason":"' . $reason . '"}',
				$this->last_line()
			);
		}

		foreach ( $lifecycle_reasons as $reason ) {
			BoosterLogger::log_exception(
				'plugin activation database unsupported',
				new DatabaseLifecycleFailure( $reason ),
				array( 'step' => 'plugin_activation' )
			);
			self::assertSame(
				'[ran-booster] plugin activation database unsupported {"step":"plugin_activation","exception_class":"RAN\\\\Storage\\\\DatabaseLifecycleFailure","exception_code":"0","reason":"' . $reason . '"}',
				$this->last_line()
			);
		}

		// Explicit caller-provided reasons are preserved.
		BoosterLogger::log_exception(
			'plugin activation database unsupported',
			new DatabaseCompatibilityFailure( 'unsupported_version' ),
			array(
				'step'   => 'plugin_activation',
				'reason' => 'unsupported',
			)
		);
		self::assertStringContainsString( '"reason":"unsupported"', $this->last_line() );

		// Unlisted or sensitive reason strings never leak into logged context.
		foreach (
			array(
				new DatabaseCompatibilityFailure( 'ghp_secret123456789012345678901234' ),
				new DatabaseCompatibilityFailure( '/var/www/site/wp-config.php' ),
				new DatabaseLifecycleFailure( 'unlisted_lifecycle_reason' ),
				new DatabaseLifecycleFailure( 'https://user:pass@example.test/db' ),
			) as $unsafe_exception
		) {
			BoosterLogger::log_exception(
				'plugin activation database unsupported',
				$unsafe_exception,
				array( 'step' => 'plugin_activation' )
			);
			$line = $this->last_line();
			self::assertStringNotContainsString( '"reason"', $line );
			self::assertStringNotContainsString( $unsafe_exception->reason(), $line );
		}
	}

	public function test_provider_failure_logs_class_code_and_only_the_closed_reason_and_typed_numbers(): void {
		$carrier = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 403, 120 ) );

		BoosterLogger::log_provider_failure(
			'provider request failed',
			$carrier,
			array(
				'operation' => 'repository_browse',
				'provider'  => 'gh',
			)
		);

		self::assertSame(
			'[ran-booster] provider request failed {"reason":"rate_limited","http_status":403,"retry_after":120,"operation":"repository_browse","provider":"gh","exception_class":"RAN\\\\RepositoryProvider\\\\ProviderRequestFailed","exception_code":"403"}',
			$this->capture->snapshot()['entries'][0]['line']
		);
	}

	public function test_source_code_reaches_capture_from_both_carriers(): void {
		$code = str_repeat( 'abuse_detected_', 4 ) . 'code';
		BoosterLogger::log_failure( 'result failed', new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ), array( 'provider' => 'gh' ) );
		BoosterLogger::log_provider_failure( 'request failed', new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: $code ) ), array( 'step' => 'browse' ) );
		$entries = $this->capture->snapshot()['entries'];
		self::assertStringContainsString( '"source_code":"abuse_detected"', $entries[0]['line'] );
		self::assertStringContainsString( '"provider":"gh"', $entries[0]['line'] );
		self::assertStringContainsString( '"source_code":"' . $code . '"', $entries[1]['line'] );
		self::assertStringContainsString( '"step":"browse"', $entries[1]['line'] );
	}

	public function test_direct_source_code_context_screens_the_original_and_non_strings(): void {
		$stringable = new class() {
			public function __toString(): string {
				throw new RuntimeException( 'Must not convert diagnostic input.' );
			}
		};
		BoosterLogger::log( 'direct', array( 'source_code' => 'api.abuse_detected' ) );
		self::assertStringContainsString( '"source_code":"api.abuse_detected"', $this->last_line() );
		foreach ( array( null, true, 123, 1.2, array(), $stringable, "abuse_detected\n", 'secret_orchid', 'token_expired', 'a%2eb', 'https://example.test/path', '<b>code</b>', str_repeat( 'a', 64 ) . '_secret' ) as $value ) {
			BoosterLogger::log( 'direct', array( 'source_code' => $value ) );
			self::assertStringNotContainsString( 'source_code', $this->last_line() );
		}
	}

	public function test_support_projection_projects_closed_source_codes_and_omits_unlisted_values(): void {
		BoosterLogger::log(
			'attempt finished',
			array(
				'source_code' => 'wp_http.http_request_failed',
				'attempt_id'  => 12,
			)
		);
		$line = $this->last_line();
		self::assertStringContainsString( 'wp_http.http_request_failed', $line );
		foreach ( array( 'abuse_detected', 'acme_private_client_slug', 'wp_http.acme_private_client_slug', 'secret_orchid' ) as $unlisted ) {
			self::assertTrue( $this->capture->append( '[ran-booster] attempt finished {"attempt_id":12,"source_code":"' . $unlisted . '"}' ) );
		}

		$report  = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $this->capture ) )->generate( array() )['text'];
		$entries = json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries'];
		self::assertCount( 5, $entries );
		self::assertSame( '12', $entries[0]['attempt'] ?? null );
		self::assertSame( 'wp_http.http_request_failed', $entries[0]['source_code'] ?? null );

		foreach ( array( 'abuse_detected', 'acme_private_client_slug', 'wp_http.acme_private_client_slug', 'secret_orchid' ) as $index => $unlisted ) {
			$unlisted_entry = $entries[ $index + 1 ];
			self::assertArrayNotHasKey( 'source_code', $unlisted_entry );
			self::assertStringNotContainsString( $unlisted, $report );
		}
	}

	public function test_a_legacy_code_logs_its_derived_reason_and_never_the_message(): void {
		BoosterLogger::log_provider_failure( 'provider request failed', new RuntimeException( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 404 ), array( 'step' => 'prepare_archive' ) );
		BoosterLogger::log_provider_failure( 'provider request failed', new RuntimeException( 'sentinel-provider-message', 0 ) );

		$entries = $this->capture->snapshot()['entries'];
		self::assertSame(
			'[ran-booster] provider request failed {"reason":"repository_not_found_or_no_access","http_status":404,"step":"prepare_archive","exception_class":"RuntimeException","exception_code":"404"}',
			$entries[0]['line']
		);
		self::assertStringNotContainsString( 'reason', $entries[1]['line'] );
		self::assertStringNotContainsString( 'http_status', $entries[1]['line'] );
		foreach ( $entries as $entry ) {
			self::assertStringNotContainsString( 'sentinel-provider-message', $entry['line'] );
			self::assertStringNotContainsString( 'ghp_', $entry['line'] );
		}
	}

	public function test_a_failure_result_logs_without_an_exception(): void {
		BoosterLogger::log_failure( 'credential validation failed', new ProviderFailure( 'credential_expired' ), array( 'operation' => 'credential_validation' ) );

		self::assertSame(
			'[ran-booster] credential validation failed {"reason":"credential_expired","operation":"credential_validation"}',
			$this->capture->snapshot()['entries'][0]['line']
		);
	}

	public function test_reason_and_number_fields_outside_the_closed_shapes_are_dropped(): void {
		foreach (
			array(
				array( 'reason', 'ghp_abcdefghijklmnop1234' ),
				array( 'reason', 'made_up_reason' ),
				array( 'reason', 'Rate limited' ),
				array( 'http_status', '404; Authorization: x' ),
				array( 'http_status', '1234567' ),
				array( 'retry_after', '-1' ),
				array( 'retry_after', 'soon' ),
				array( 'credential_count', 'two' ),
				array( 'credential_count', '1234567' ),
				array( 'plugin_count', '-1' ),
				array( 'theme_count', '2.5' ),
			) as $case
		) {
			BoosterLogger::log(
				'shape',
				array(
					$case[0] => $case[1],
					'step'   => 'ok',
				)
			);
		}
		BoosterLogger::log(
			'shape',
			array(
				'reason'      => 'http_timeout',
				'http_status' => '504',
				'retry_after' => '30',
			)
		);
		BoosterLogger::log( 'shape', array( 'credential_count' => '3' ) );
		BoosterLogger::log(
			'release switch',
			array(
				'event'        => 'release_switch',
				'outcome_code' => 'release_enabled',
				'reason'       => 'installed',
			)
		);

		$entries = $this->capture->snapshot()['entries'];
		foreach ( array_slice( $entries, 0, 11 ) as $entry ) {
			self::assertSame( 1, preg_match( '/\{"step":"ok"\}\z/', $entry['line'] ), $entry['line'] );
		}
		self::assertStringEndsWith( '{"reason":"http_timeout","http_status":"504","retry_after":"30"}', $entries[11]['line'] );
		self::assertStringEndsWith( '{"credential_count":"3"}', $entries[12]['line'] );
		self::assertStringEndsWith( '{"event":"release_switch","outcome_code":"release_enabled","reason":"installed"}', $entries[13]['line'] );
	}

	public function test_context_values_shaped_like_secrets_paths_urls_digests_or_markup_are_dropped(): void {
		$shapes = array(
			'token'  => 'ghp_abcdefghijklmnop1234',
			'url'    => 'https://user:pass@example.com/x',
			'path'   => '/Users/someone/site/wp-content/file.php',
			'digest' => str_repeat( 'ab', 24 ),
			'markup' => '<script>alert(1)</script>',
			'long'   => str_repeat( 'a', 192 ),
		);
		foreach ( $shapes as $shape => $value ) {
			BoosterLogger::log(
				'shape ' . $shape,
				array(
					'resolved_ref'   => $value,
					'exception_code' => $value,
					'step'           => 'ok',
				)
			);
		}
		foreach ( $this->capture->snapshot()['entries'] as $entry ) {
			self::assertSame( 1, preg_match( '/\{"step":"ok"\}\z/', $entry['line'] ), $entry['line'] );
		}
	}

	public function test_exact_commit_ids_and_correlation_ids_survive_the_value_screen(): void {
		BoosterLogger::log(
			'ids',
			array(
				'resolved_ref'   => str_repeat( 'a', 40 ),
				'correlation_id' => str_repeat( 'b', 32 ),
			)
		);
		BoosterLogger::log(
			'near',
			array(
				'resolved_ref'   => str_repeat( 'a', 41 ) . 'Z',
				'correlation_id' => str_repeat( 'b', 33 ),
			)
		);
		$entries = $this->capture->snapshot()['entries'];
		self::assertStringContainsString( '"resolved_ref":"' . str_repeat( 'a', 40 ) . '","correlation_id":"' . str_repeat( 'b', 32 ) . '"', $entries[0]['line'] );
		self::assertStringNotContainsString( 'resolved_ref', $entries[1]['line'] );
		self::assertStringNotContainsString( 'correlation_id', $entries[1]['line'] );
	}

	public function test_every_fixed_diagnostic_id_in_production_code_survives_the_value_screen(): void {
		$ids = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/RAN', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				// A trailing underscore marks a prefix that a longer id is built from, not an id.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a test.
				preg_match_all( "/'(ran_booster_[a-z0-9_]{20,}[a-z0-9])'/", (string) file_get_contents( $file->getPathname() ), $found );
				$ids = array_merge( $ids, $found[1] );
			}
		}
		$ids = array_unique( $ids );
		self::assertContains( 'ran_booster_storage_transaction_unavailable', $ids );
		self::assertContains( 'ran_booster_storage_invalid_provider_identity', $ids );
		foreach ( $ids as $id ) {
			BoosterLogger::log( 'id', array( 'diagnostic_id' => $id ) );
		}
		$lines = implode( "\n", array_column( $this->capture->snapshot()['entries'], 'line' ) );
		foreach ( $ids as $id ) {
			self::assertStringContainsString( '"diagnostic_id":"' . $id . '"', $lines, $id );
		}
	}

	public function test_token_like_runs_are_still_dropped_from_diagnostic_ids(): void {
		foreach ( array( 'Ab3dEf9hIjKlMnOpQrStUvWxYz0123456789AbCdEf', 'ghp_' . str_repeat( 'a', 36 ), str_repeat( 'a', 30 ) . '12345678', str_repeat( 'ab', 16 ) ) as $value ) {
			BoosterLogger::log(
				'tokenish',
				array(
					'diagnostic_id' => $value,
					'step'          => 'ok',
				)
			);
		}
		foreach ( $this->capture->snapshot()['entries'] as $entry ) {
			self::assertStringEndsWith( '{"step":"ok"}', $entry['line'] );
		}
	}

	/** True when the logger's one-line folding leaves the text exactly as written. */
	private static function is_one_line_stable( string $text ): bool {
		$folded = preg_replace( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text );

		return '' !== trim( $text ) && trim( $text ) === $text && $folded === $text;
	}

	/** @return array<string, array{string}> */
	private static function corpus_group( string $group ): array {
		/** @var array<string, array<string, string>> $corpus */
		$corpus = require dirname( __DIR__, 2 ) . '/vendor/ran/updater-support/tests/fixtures/failure-text-corpus.php';
		$rows   = array();
		foreach ( $corpus[ $group ] as $label => $text ) {
			$rows[ $label ] = array( $text );
		}

		return $rows;
	}

	/**
	 * Hostile entries the logger can screen as written. The logger folds control, format and
	 * line-separator characters and surrounding space into single spaces before screening (so a
	 * multi-line value stays one log line), which makes those entries ordinary text by then.
	 *
	 * @return array<string, array{string}>
	 */
	public static function hostile_corpus(): array {
		return array_filter(
			self::corpus_group( 'hostile' ),
			static fn ( array $row ): bool => self::is_one_line_stable( $row[0] )
		);
	}

	/** @return array<string, array{string}> */
	public static function strict_only_corpus(): array {
		return self::corpus_group( 'strict_only' );
	}

	/** @return array<string, array{string}> */
	public static function benign_corpus(): array {
		return array_filter(
			self::corpus_group( 'benign' ),
			static fn ( array $row ): bool => strlen( $row[0] ) <= 191 && self::is_one_line_stable( $row[0] )
		);
	}

	/** @return array<string, array{string}> */
	public static function identifier_corpus(): array {
		return self::corpus_group( 'identifiers' );
	}

	/** @return array<string, array{string}> */
	public static function not_identifier_corpus(): array {
		return array_filter(
			self::corpus_group( 'not_identifiers' ),
			static fn ( array $row ): bool => self::is_one_line_stable( $row[0] )
		);
	}

	public function test_branch_refusal_accepts_only_the_original_closed_string(): void {
		BoosterLogger::log( 'attempt finished', array( 'branch_refusal' => 'target_is_working_copy' ) );
		self::assertStringContainsString( '"branch_refusal":"target_is_working_copy"', $this->last_line() );
		foreach ( array( null, true, 1, 1.0, array(), new \stdClass(), '', 'future_reason', "target_is_working_copy\n", 'target_is_working_copy' . str_repeat( ' ', 300 ) . 'password=canary' ) as $value ) {
			BoosterLogger::log( 'attempt finished', array( 'branch_refusal' => $value ) );
			self::assertStringNotContainsString( 'branch_refusal', $this->last_line() );
			self::assertStringNotContainsString( 'canary', $this->last_line() );
		}
		self::assertCount( 61, ProviderFailure::REASONS );
	}

	private function last_line(): string {
		$entries = $this->capture->snapshot()['entries'];
		$entry   = end( $entries );
		self::assertIsArray( $entry );

		return $entry['line'];
	}

	#[DataProvider( 'hostile_corpus' )]
	public function test_every_hostile_corpus_entry_is_withheld_from_the_message_and_dropped_from_every_string_value( string $text ): void {
		BoosterLogger::log(
			$text,
			array(
				'attempt_id' => $text,
				'step'       => 'ok',
			)
		);

		$line = $this->last_line();
		self::assertSame( '[ran-booster] message withheld {"step":"ok"}', $line );
	}

	#[DataProvider( 'strict_only_corpus' )]
	public function test_credential_prose_is_kept_in_the_message_and_dropped_from_values( string $text ): void {
		BoosterLogger::log( $text, array( 'attempt_id' => $text ) );

		$line = $this->last_line();
		self::assertStringStartsWith( '[ran-booster] ' . trim( $text ), $line, 'The message is Core text screened by shape only.' );
		self::assertStringNotContainsString( '"attempt_id"', $line, 'Any other string value is untrusted and screened by the strict mode.' );
	}

	#[DataProvider( 'benign_corpus' )]
	public function test_benign_corpus_entries_survive_in_a_free_text_value( string $text ): void {
		BoosterLogger::log( 'free text', array( 'attempt_id' => $text ) );

		self::assertStringContainsString( '"attempt_id":' . wp_json_encode( $text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $this->last_line() );
	}

	#[DataProvider( 'identifier_corpus' )]
	public function test_closed_identifiers_survive_in_identifier_keys( string $id ): void {
		BoosterLogger::log( 'id', array( 'step' => $id ) );

		self::assertStringContainsString( '"step":' . wp_json_encode( $id, JSON_UNESCAPED_SLASHES ), $this->last_line() );
	}

	#[DataProvider( 'not_identifier_corpus' )]
	public function test_non_identifiers_are_dropped_from_identifier_keys( string $id ): void {
		BoosterLogger::log( 'id', array( 'step' => $id ) );

		self::assertStringNotContainsString( 'step', $this->last_line() );
	}

	public function test_dotted_and_dashed_closed_ids_are_kept_and_a_credential_message_is_withheld(): void {
		BoosterLogger::log(
			'token ghp_abcdefghijklmnop1234 failed',
			array(
				'diagnostic_id' => 'gh.credential.valid',
				'provider'      => 'github-fine-grained',
			)
		);

		self::assertSame( '[ran-booster] message withheld {"diagnostic_id":"gh.credential.valid","provider":"github-fine-grained"}', $this->last_line() );
	}

	/** @return array<string, array{string, bool}> */
	public static function stored_ids(): array {
		return array(
			'leading digit'              => array( '3d-flipbook', true ),
			'trailing underscore'        => array( 'my_plugin_', true ),
			'double underscore'          => array( 'plugin__x', true ),
			'hex-like short slug'        => array( 'a1b2c3d4e5f6a7b8c9', true ),
			'long alphanumeric run'      => array( str_repeat( 'a', 30 ) . '-tools', true ),
			'sk inside a word'           => array( 'disk-image', true ),
			'dotted notice code'         => array( 'ran_booster.admin-error', true ),
			'longest accepted'           => array( 'z' . str_repeat( 'y', 190 ), true ),
			'one over the bound'         => array( 'z' . str_repeat( 'y', 191 ), false ),
			'classic token'              => array( 'ghp_abcdefghijklmnop1234', false ),
			'fine grained token'         => array( 'github_pat_abcdefghijklmnop', false ),
			'gitlab token'               => array( 'glpat-abcdefghijkl', false ),
			'payment key'                => array( 'sk-abcdefghijkl', false ),
			'npm token'                  => array( 'npm_abcdefghijkl', false ),
			'digest word'                => array( 'sha256_abcdef', false ),
			'forty hex'                  => array( str_repeat( 'ab', 20 ), false ),
			'long slug with hex letters' => array( 'advanced-custom-fields-pro-extended-database-feed-cache-deed', true ),
			'long accessible slug'       => array( 'bbpress-notify-nospam-for-accessible-feedback-and-decade-badge-fade', true ),
			'long cafe slug'             => array( 'my-cafe-and-bed-and-breakfast-deadline-facade-accessible-feedback', true ),
			'hex run'                    => array( 'deadbeefdeadbeefdeadbeefdeadbeef', false ),
			'separated hex run'          => array( 'dead-beef-dead-beef-dead-beef-dead-beef', false ),
			'wordpress cookie name'      => array( 'wordpress_logged_in_abc', false ),
			'settings cookie name'       => array( 'wp-settings-1', false ),
			'uppercase'                  => array( 'My-Plugin', false ),
			'slash'                      => array( 'dir/plugin', false ),
			'leading separator'          => array( '-plugin', false ),
		);
	}

	#[DataProvider( 'stored_ids' )]
	public function test_package_slugs_and_notice_codes_keep_the_shape_core_stores_them_in( string $value, bool $kept ): void {
		foreach ( array( 'package_slug', 'diagnostic_id' ) as $key ) {
			BoosterLogger::log( 'stored', array( $key => $value ) );
			self::assertSame( $kept, str_contains( $this->last_line(), '"' . $key . '"' ), $key . ' ' . $value );
		}
	}

	public function test_exception_code_and_class_bounds_are_exact(): void {
		foreach ( array(
			'1234567890'  => true,
			'12345678901' => false,
			'-5'          => true,
		) as $code => $kept ) {
			BoosterLogger::log( 'code', array( 'exception_code' => (string) $code ) );
			self::assertSame( $kept, str_contains( $this->last_line(), 'exception_code' ), (string) $code );
		}
		foreach ( array(
			str_repeat( 'a_', 95 ) . 'a'         => true,
			str_repeat( 'a_', 96 )               => false,
			'RAN\\Deployment\\DeploymentFailure' => true,
			'RAN\\ghp_abcdefghijklmnop1234'      => false,
			'RAN\\GHP_abcdefghijklmnop1234'      => false,
			'Vendor\\github_pat_abc'             => false,
			'RAN\\' . str_repeat( 'a', 41 )      => false,
		) as $class => $kept ) {
			BoosterLogger::log( 'class', array( 'exception_class' => (string) $class ) );
			self::assertSame( $kept, str_contains( $this->last_line(), 'exception_class' ), (string) $class );
		}
	}

	public function test_the_exact_correlation_id_is_kept_locally_and_anything_else_is_dropped(): void {
		foreach ( array( str_repeat( 'a', 32 ), str_repeat( 'A', 32 ), str_repeat( 'a', 31 ), 'attempt-1' ) as $value ) {
			BoosterLogger::log( 'correlation', array( 'correlation_id' => $value ) );
			$line = $this->last_line();
			if ( str_repeat( 'a', 32 ) === $value ) {
				self::assertStringContainsString( '"correlation_id":"' . $value . '"', $line );
			} else {
				self::assertStringNotContainsString( 'correlation_id', $line, $value );
			}
		}
	}

	public function test_resolved_ref_accepts_exact_commit_ids_and_closed_ids_only(): void {
		foreach ( array( str_repeat( 'a', 40 ), str_repeat( 'b', 64 ), 'branch_main', str_repeat( 'a', 39 ), str_repeat( 'A', 40 ), 'refs/heads/main' ) as $value ) {
			BoosterLogger::log( 'ref', array( 'resolved_ref' => $value ) );
			$kept = str_contains( $this->last_line(), 'resolved_ref' );
			self::assertSame( in_array( $value, array( str_repeat( 'a', 40 ), str_repeat( 'b', 64 ), 'branch_main' ), true ), $kept, $value );
		}
	}

	public function test_a_state_transition_is_exactly_two_closed_ids(): void {
		foreach ( array( 'new->running', 'queued->running' ) as $value ) {
			BoosterLogger::log( 'moved', array( 'transition' => $value ) );
			self::assertStringContainsString( '"transition":"' . str_replace( '>', '\u003e', $value ), str_replace( '>', '\u003e', $this->last_line() ) );
		}
		foreach ( array( 'new->', '->running', 'a->b->c', 'ghp_abcdefghijklmnop1234->running', 'new>running' ) as $value ) {
			BoosterLogger::log( 'moved', array( 'transition' => $value ) );
			self::assertStringNotContainsString( 'transition', $this->last_line(), $value );
		}
	}

	public function test_only_integer_exception_codes_and_plain_class_names_are_recorded(): void {
		BoosterLogger::log_exception( 'integer', new RuntimeException( 'x', 73 ) );
		self::assertStringContainsString( '"exception_class":"RuntimeException","exception_code":"73"', $this->last_line() );

		BoosterLogger::log_exception( 'string code', new \PDOException( 'x' ) );
		self::assertStringContainsString( '"exception_class":"PDOException","exception_code":"0"', $this->last_line() );

		$exception = new class( 'x' ) extends RuntimeException {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- Test double reports a string code, as some database exceptions do.
			public function __construct( string $message ) {
				parent::__construct( $message );
				$this->code = 'HY000';
			}
		};
		BoosterLogger::log_exception( 'string state', $exception, array( 'step' => 'ok' ) );
		$digits = new class( 'x' ) extends RuntimeException {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- Test double reports a digit-only string code, as SQLSTATE values can be.
			public function __construct( string $message ) {
				parent::__construct( $message );
				$this->code = '23000';
			}
		};
		BoosterLogger::log_exception( 'digit state', $digits, array( 'step' => 'ok' ) );
		self::assertStringNotContainsString( 'exception_code', $this->last_line(), 'Only an integer code is recorded, even when a string code is all digits.' );
		$line = $this->last_line();
		self::assertStringNotContainsString( 'exception_code', $line );
		self::assertStringNotContainsString( 'exception_class', $line, 'An anonymous class name carries a path and is dropped.' );
		self::assertStringNotContainsString( 'HY000', $line );

		// A class name is declared code, not remote text: only its closed spelling is checked.
		BoosterLogger::log(
			'forged',
			array(
				'exception_class' => 'Vendor\\Not A Class/Name',
				'exception_code'  => 'HY000',
			)
		);
		self::assertSame( '[ran-booster] forged []', $this->last_line() );
	}

	public function test_the_shared_token_prefixes_leave_the_stored_id_shape_unchanged(): void {
		self::assertSame(
			'/\A(?!.*(?<![a-z0-9])(?:gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|xox[abprs]-|xapp-|npm_|(?:sk|pk|rk)_(?:live|test)_|sk-|shp(?:at|ca|pa|ss)_|dop_v1_|ya29\.|wordpress_(?:logged_in|sec|test_cookie)|wp-settings-|private[ _.-]?key|sha[ _-]?[0-9]|md5|blake2))(?!(?:[0-9a-f][._-]*){32})[a-z0-9][a-z0-9._-]{0,190}\z/',
			( new \ReflectionClassConstant( BoosterLogger::class, 'STORED_ID' ) )->getValue()
		);
	}

	public function test_the_context_allow_list_cannot_grow_without_changing_this_test(): void {
		$keys = ( new \ReflectionClassConstant( BoosterLogger::class, 'SAFE_CONTEXT_KEYS' ) )->getValue();
		self::assertIsArray( $keys );
		self::assertSame(
			array( 'attempt_id', 'branch_detail', 'branch_reason', 'branch_refusal', 'correlation_id', 'credential_count', 'diagnostic_id', 'event', 'exception_class', 'exception_code', 'http_status', 'operation', 'outcome_code', 'package_slug', 'peak_memory_mb', 'plugin_count', 'provider', 'provider_source', 'reason', 'resolved_by', 'resolved_ref', 'retry_after', 'source', 'source_code', 'state', 'step', 'theme_count', 'transition' ),
			array_keys( $keys )
		);
	}

	public function test_provider_source_accepts_only_bundled_or_addon_and_projects_safely(): void {
		foreach ( array( 'bundled', 'addon' ) as $index => $source ) {
			BoosterLogger::log(
				'provider registration provider factory failed',
				array(
					'step'            => 'provider_factory',
					'provider'        => 'gh',
					'provider_source' => $source,
				)
			);
			$line = $this->last_line();
			self::assertSame(
				'[ran-booster] provider registration provider factory failed {"step":"provider_factory","provider":"gh","provider_source":"' . $source . '"}',
				$line
			);
			$report  = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $this->capture ) )->generate( array() )['text'];
			$entries = json_decode( $report, true, 512, JSON_THROW_ON_ERROR )['sections']['logging']['data']['entries'];
			self::assertSame( $source, $entries[ $index ]['provider_source'] ?? null );
		}

		foreach ( array( null, true, false, 0, 1, 1.5, array(), new \stdClass(), '', ' bundled', "addon\n", 'bundled_failed', 'ghp_secret123456789012345678901234', '/var/www/plugin.php' ) as $unsafe ) {
			BoosterLogger::log(
				'provider registration provider factory failed',
				array(
					'step'            => 'provider_factory',
					'provider_source' => $unsafe,
				)
			);
			self::assertStringNotContainsString( 'provider_source', $this->last_line() );
			self::assertStringEndsWith( '{"step":"provider_factory"}', $this->last_line() );
		}
	}

	/** @return iterable<string, array{mixed, ?string}> */
	public static function peak_memory_cases(): iterable {
		yield 'integer megabytes' => array( 32, '32' );
		yield 'zero megabytes' => array( 0, '0' );
		yield 'rounded float' => array( 42.37, '42.4' );
		yield 'negative integer' => array( -1, null );
		yield 'negative float' => array( -0.1, null );
		yield 'not a number' => array( NAN, null );
		yield 'infinity' => array( INF, null );
		yield 'numeric string dropped' => array( '32.5', null );
		yield 'secret token dropped' => array( 'ghp_secret123456789012345678901234', null );
		yield 'boolean dropped' => array( true, null );
		yield 'null dropped' => array( null, null );
		yield 'array dropped' => array( array( 32 ), null );
	}

	#[DataProvider( 'peak_memory_cases' )]
	public function test_peak_memory_mb_accepts_only_non_negative_finite_numbers( mixed $input, ?string $expected_json ): void {
		BoosterLogger::log( 'attempt finished', array( 'peak_memory_mb' => $input ) );
		if ( null === $expected_json ) {
			self::assertStringNotContainsString( 'peak_memory_mb', $this->last_line() );
		} else {
			self::assertSame( '[ran-booster] attempt finished {"peak_memory_mb":' . $expected_json . '}', $this->last_line() );
		}
	}

	public function test_closed_fatal_exit_reasons_survive_screening(): void {
		foreach ( array( 'abrupt_exit', 'fatal_memory_exhausted', 'fatal_time_exceeded', 'fatal_parse_error', 'fatal_compile_error', 'fatal_core_error', 'fatal_user_error', 'fatal_recoverable_error', 'fatal_error' ) as $reason ) {
			BoosterLogger::log( 'deployment execution terminated unexpectedly', array( 'reason' => $reason ) );
			self::assertSame( '[ran-booster] deployment execution terminated unexpectedly {"reason":"' . $reason . '"}', $this->last_line() );
		}
	}

	/** @return iterable<string, array{mixed, ?string}> */
	public static function branch_detail_cases(): iterable {
		yield 'snake_case code' => array( 'path_dot_segment', 'path_dot_segment' );
		yield 'header name with space' => array( 'Requires PHP', 'Requires PHP' );
		yield 'http code' => array( 'http_404', 'http_404' );
		yield 'max length 64' => array( 'archive_entry_path_dot_segment_boundary_check_code_sixty_four_xy', 'archive_entry_path_dot_segment_boundary_check_code_sixty_four_xy' );
		yield 'over 64 chars' => array( 'archive_entry_path_dot_segment_boundary_check_code_sixty_four_xyz', null );
		yield 'github token' => array( 'ghp_secret123456789012345678901234', null );
		yield 'authorization header' => array( 'Authorization: Bearer secret-canary', null );
		yield 'url' => array( 'https://example.test/archive.zip', null );
		yield 'file path' => array( '/etc/passwd', null );
		yield 'newline control' => array( "path_dot_segment\nextra", null );
		yield 'leading space' => array( ' Requires PHP', null );
		yield 'trailing space' => array( 'Requires PHP ', null );
		yield '32-hex digest' => array( str_repeat( 'a', 32 ), null );
		yield 'non-string' => array( 404, null );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'branch_detail_cases' )]
	public function test_branch_detail_validates_screened_codes_and_drops_unsafe_values( mixed $input, ?string $expected ): void {
		self::assertSame( $expected, BoosterLogger::screened_branch_detail( $input ) );
		BoosterLogger::log( 'attempt finished', array( 'branch_detail' => $input ) );
		if ( null === $expected ) {
			self::assertStringNotContainsString( 'branch_detail', $this->last_line() );
			if ( is_string( $input ) && '' !== trim( $input ) ) {
				self::assertStringNotContainsString( trim( $input ), $this->last_line() );
			}
		} else {
			self::assertSame( '[ran-booster] attempt finished {"branch_detail":"' . $expected . '"}', $this->last_line() );
		}
	}

	public function test_branch_reason_accepts_only_closed_failure_reasons_and_drops_unsafe_values(): void {
		BoosterLogger::log( 'attempt finished', array( 'branch_reason' => 'core_wordpress_failed' ) );
		self::assertSame( '[ran-booster] attempt finished {"branch_reason":"core_wordpress_failed"}', $this->last_line() );

		foreach (
			array(
				false,
				true,
				1,
				0,
				1.5,
				null,
				'',
				'   ',
				' working_copy ',
				' core_wordpress_failed ',
				"core_wordpress_failed\n",
				'not_a_reason',
				'secret_canary',
				'https://example.test/a?token=1',
				'<b>bad</b>',
			) as $unsafe
		) {
			BoosterLogger::log( 'attempt finished', array( 'branch_reason' => $unsafe ) );
			self::assertStringNotContainsString( 'branch_reason', $this->last_line() );
			if ( is_string( $unsafe ) && '' !== trim( $unsafe ) ) {
				self::assertStringNotContainsString( trim( $unsafe ), $this->last_line() );
			}
		}
	}

	public function test_wp_http_error_classification_logs_closed_transport_reasons_without_leaking_messages_or_urls(): void {
		$secret_url = 'https://cdn.example.test/archive.zip?token=secret-url-canary';
		$wp_error   = static function ( string $code, string $message ): object {
			return new class( $code, $message ) {
				public function __construct( private string $code, private string $message ) {}
				public function get_error_code(): string {
					return $this->code;
				}
				public function get_error_message(): string {
					return $this->message;
				}
			};
		};

		$cases = array(
			'blocked by code'            => array( $wp_error( 'http_request_not_executed', 'User has blocked requests through HTTP. ' . $secret_url ), 'blocked_by_site', 'wp_http.http_request_not_executed' ),
			'blocked by prose'           => array( $wp_error( 'http_request_failed', 'WP_HTTP_BLOCK_EXTERNAL prevented ' . $secret_url ), 'blocked_by_site', 'wp_http.http_request_failed' ),
			'timeout by non-stock code'  => array( $wp_error( 'http_request_timed_out', 'Timed out fetching ' . $secret_url ), 'http_timeout', null ),
			'timeout by curl 28'         => array( $wp_error( 'http_request_failed', 'cURL error 28: Operation timed out on ' . $secret_url ), 'http_timeout', 'wp_http.http_request_failed' ),
			'dns by non-stock code'      => array( $wp_error( 'http_dns_failed', 'DNS error for ' . $secret_url ), 'dns_failed', null ),
			'dns by curl 6'              => array( $wp_error( 'http_request_failed', 'cURL error 6: Could not resolve host ' . $secret_url ), 'dns_failed', 'wp_http.http_request_failed' ),
			'tls by non-stock code'      => array( $wp_error( 'http_tls_failed', 'TLS handshake failed for ' . $secret_url ), 'tls_failed', null ),
			'tls by curl 60'             => array( $wp_error( 'http_request_failed', 'cURL error 60: SSL certificate problem on ' . $secret_url ), 'tls_failed', 'wp_http.http_request_failed' ),
			'curl 60 beats timeout host' => array( $wp_error( 'http_request_failed', 'cURL error 60: SSL certificate problem for https://timeout.example.test/archive.zip' ), 'tls_failed', 'wp_http.http_request_failed' ),
			'curl 6 beats timeout host'  => array( $wp_error( 'http_request_failed', 'cURL error 6: Could not resolve host: timeout.example.test' ), 'dns_failed', 'wp_http.http_request_failed' ),
			'curl 28 beats ssl host'     => array( $wp_error( 'http_request_failed', 'cURL error 28: Operation timed out on https://ssl.example.test/archive.zip' ), 'http_timeout', 'wp_http.http_request_failed' ),
			'curl 7 beats timeout host'  => array( $wp_error( 'http_request_failed', 'cURL error 7: Failed to connect to timeout.example.test port 443' ), 'transport_other', 'wp_http.http_request_failed' ),
			'stock http_failure'         => array( $wp_error( 'http_failure', 'No HTTP transports available for ' . $secret_url ), 'transport_other', 'wp_http.http_failure' ),
			'stock http_no_url'          => array( $wp_error( 'http_no_url', 'No URL provided for ' . $secret_url ), 'transport_other', 'wp_http.http_no_url' ),
			'stock http_no_file'         => array( $wp_error( 'http_no_file', 'Could not create temp file for ' . $secret_url ), 'transport_other', 'wp_http.http_no_file' ),
			'stock http_404'             => array( $wp_error( 'http_404', 'Not Found ' . $secret_url ), 'transport_other', 'wp_http.http_404' ),
			'fallback other'             => array( $wp_error( 'http_request_failed', 'Unexpected socket close on ' . $secret_url ), 'transport_other', 'wp_http.http_request_failed' ),
			'unsafe code screened'       => array( $wp_error( 'secret_token_code', 'cURL error 28: timed out ' . $secret_url ), 'http_timeout', null ),
			'synthetic hostname omitted' => array( $wp_error( 'internal.example.test', 'cURL error 28: timed out ' . $secret_url ), 'http_timeout', null ),
			'private slug omitted'       => array( $wp_error( 'acme_client_portal', 'cURL error 6: Could not resolve host ' . $secret_url ), 'dns_failed', null ),
			'opaque custom code omitted' => array( $wp_error( 'opaque_proxy_fault', 'Unexpected socket close on ' . $secret_url ), 'transport_other', null ),
			'padded stock code omitted'  => array( $wp_error( 'http_request_failed ', 'Unexpected socket close on ' . $secret_url ), 'transport_other', null ),
		);

		foreach ( $cases as $label => [ $error, $expected_reason, $expected_source ] ) {
			BoosterLogger::log_wp_http_error( 'download failed', $error, array( 'step' => 'download' ) );
			$line = $this->last_line();
			self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $line, $label );
			self::assertStringContainsString( '"step":"download"', $line, $label );
			if ( null !== $expected_source ) {
				self::assertStringContainsString( '"source_code":"' . $expected_source . '"', $line, $label );
			} else {
				self::assertStringNotContainsString( 'source_code', $line, $label );
			}
			self::assertStringNotContainsString( 'secret-url-canary', $line, $label );
			self::assertStringNotContainsString( 'cdn.example.test', $line, $label );
			self::assertStringNotContainsString( 'timeout.example.test', $line, $label );
			self::assertStringNotContainsString( 'ssl.example.test', $line, $label );
			self::assertStringNotContainsString( 'internal.example.test', $line, $label );
			self::assertStringNotContainsString( 'acme_client_portal', $line, $label );
			self::assertStringNotContainsString( 'opaque_proxy_fault', $line, $label );
		}
	}

	public function test_inactive_or_broken_capture_does_not_affect_logging_callers(): void {
		$this->capture->stop();
		self::assertFalse( BoosterLogger::log( 'after stop', array( 'step' => 'ignored' ) ) );
		self::assertSame( array(), $this->capture->snapshot()['entries'] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write malformed capture bytes to exercise fail-open logging.
		file_put_contents( $this->directory . '/ran-booster-debug.php', 'corrupt' );
		self::assertFalse( BoosterLogger::log( 'unsafe file', array( 'step' => 'ignored' ) ) );
		self::assertSame( 'malformed', $this->capture->snapshot()['state'] );
	}

	/** @return iterable<string, array{bool}> */
	public static function webhook_logging_modes(): iterable {
		yield 'WordPress log enabled' => array( true );
		yield 'WordPress log disabled' => array( false );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'webhook_logging_modes' )]
	public function test_webhook_capture_never_reaches_direct_php_logging( bool $enabled ): void {
		define( 'WP_DEBUG_LOG', $enabled );
		$path = $this->directory . '/wordpress-debug.log';
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Isolated subprocess owns this direct PHP log destination.
		self::assertNotFalse( ini_set( 'error_log', $path ) );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Positive control proves the real direct log is reachable.
		error_log( 'direct log control' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the isolated direct log fixture.
		$baseline = file_get_contents( $path );
		self::assertIsString( $baseline );
		self::assertStringContainsString( 'direct log control', $baseline );
		foreach ( \RAN\RepositoryProvider\WebhookRejected::REASONS as $reason ) {
			$this->capture->start();
			self::assertTrue( BoosterLogger::capture_webhook( $reason ) );
			self::assertSame( array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"' . $reason . '"}' ), array_column( $this->capture->snapshot()['entries'], 'line' ) );
			self::assertFalse( BoosterLogger::capture_webhook( $reason ) );
		}
		foreach ( array( 'unknown', "signature_missing\n", str_repeat( 'a', 160 ) . 'signature_missing' ) as $hostile ) {
			$this->capture->start();
			self::assertFalse( BoosterLogger::capture_webhook( $hostile ) );
			self::assertSame( array(), $this->capture->snapshot()['entries'] );
		}
		$this->capture->stop();
		self::assertFalse( BoosterLogger::capture_webhook( 'signature_missing' ) );
		$this->capture->delete();
		self::assertFalse( BoosterLogger::capture_webhook( 'signature_missing' ) );
		BoosterLogger::configure_capture( new TemporaryDebugCapture( null ) );
		self::assertFalse( BoosterLogger::capture_webhook( 'signature_missing' ) );
		BoosterLogger::configure_capture( null );
		self::assertFalse( BoosterLogger::capture_webhook( 'signature_missing' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exact bytes prove every webhook path left the direct log untouched.
		self::assertSame( $baseline, file_get_contents( $path ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_word_press_debug_logging_remains_enabled_alongside_capture(): void {
		$wordpress_log = $this->directory . '/wordpress-debug.log';
		define( 'WP_DEBUG_LOG', true );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Separate-process test redirects PHP's normal error-log destination to a disposable fixture.
		self::assertNotFalse( ini_set( 'error_log', $wordpress_log ) );

		self::assertTrue( BoosterLogger::log( 'dual destination', array( 'step' => 'logging' ) ) );

		$expected = '[ran-booster] dual destination {"step":"logging"}';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertStringContainsString( $expected, (string) file_get_contents( $wordpress_log ) );
		self::assertSame( $expected, $this->capture->snapshot()['entries'][0]['line'] );
	}
}
