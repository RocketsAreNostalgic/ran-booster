<?php
/**
 * Shared one-way fixture builders and assertion helpers for Troubleshooting test suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Assert;
use RAN\Activity\ActivityStore;
use RAN\Admin\{AdminAddOnRegistry, AdminAddOnTab};
use RAN\Extension\ExtensionMetadata;
use RAN\Storage\{PluginRepository, ThemeRepository};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Troubleshooting\DiagnosticRunStore;
use RAN\Webhook\WebhookStateStore;

/**
 * Pure static fixture and assertion helpers shared across tests/Troubleshooting/ suites.
 *
 * @phpstan-import-type DiagnosticRun from DiagnosticRunStore
 * @phpstan-import-type DiagnosticRow from DiagnosticRunStore
 */
final class TroubleshootingTestFixtures {

	/** Build an associative array concisely from snake_case named arguments.
	 * @return array<string, mixed>
	 */
	public static function assoc( mixed ...$fields ): array {
		$result = array();
		foreach ( $fields as $key => $value ) {
			$result[ (string) $key ] = $value;
		}
		return $result;
	}

	/** Minimal database double exposing a fixed db_version() response. */
	public static function db_wpdb( string $version = '8.4.6' ): object {
		return new class( $version ) {
			public function __construct( private readonly string $version ) {}
			public function db_version(): string {
				return $this->version;
			}
		};
	}

	/** @param list<array<string, mixed>> $records */
	public static function plugin_repository( array $records = array(), bool $truncated = false ): PluginRepository {
		return new class( $records, $truncated ) extends PluginRepository {
			/** @param list<array<string, mixed>> $records */
			public function __construct( private readonly array $records, private readonly bool $truncated ) {}
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => $this->truncated,
					'records'   => array_slice( $this->records, 0, $limit ),
				);
			}
		};
	}

	/** @param list<array<string, mixed>> $records */
	public static function theme_repository( array $records = array(), bool $truncated = false ): ThemeRepository {
		return new class( $records, $truncated ) extends ThemeRepository {
			/** @param list<array<string, mixed>> $records */
			public function __construct( private readonly array $records, private readonly bool $truncated ) {}
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => $this->truncated,
					'records'   => array_slice( $this->records, 0, $limit ),
				);
			}
		};
	}

	/** @return array<string, string> */
	public static function package_row( string $package, string $repository = 'owner/repository', string $provider = 'gh', string $policy = 'manual', string $source = 'branch', string $branch = 'main', ?string $has_subdirectory = null, ?string $subdirectory = null ): array {
		$row = array(
			'package'           => $package,
			'repository'        => $repository,
			'branch'            => $branch,
			'provider'          => $provider,
			'deployment_policy' => $policy,
			'source'            => $source,
		);
		if ( null !== $has_subdirectory ) {
			$row['has_subdirectory'] = $has_subdirectory;
		}
		if ( null !== $subdirectory ) {
			$row['subdirectory'] = $subdirectory;
		}
		return $row;
	}

	/**
	 * Build an in-memory ActivityStore primed with the current schema version and optional read rows.
	 *
	 * @param list<object>           $rows
	 * @param-out ActivityConnection $connection
	 */
	public static function activity_store( array $rows = array(), ?ActivityConnection &$connection = null ): ActivityStore {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		if ( array() !== $rows ) {
			$connection->read_results = array( $rows );
		}
		return new ActivityStore( $connection );
	}

	/** @param array<string, mixed> $extra */
	public static function activity_row( string $id, string $operation = 'update', string $status = 'succeeded', string $subject_type = 'plugin', string $subject_identity = 'demo/demo.php', string $provider = 'gh', ?string $reason = null, ?string $stage = null, ?string $facts = null, ?string $provenance = null, ?string $correlation = null, array $extra = array() ): object {
		$optional = array_filter( self::assoc( reason: $reason, stage: $stage, facts: $facts, provenance: $provenance, correlation: $correlation ), static fn ( mixed $v ): bool => null !== $v );
		return (object) ( self::assoc( id: $id, subject_type: $subject_type, subject_identity: $subject_identity, provider: $provider, operation: $operation, status: $status ) + $optional + $extra );
	}

	/** @return DiagnosticRow */
	public static function diagnostic_row( string $code = 'provider.check', string $status = 'pass', string $message = 'Provider result details omitted by the sharing policy.', string $remediation = 'Review the immediate diagnostic results locally.' ): array {
		return array(
			'status'      => $status,
			'code'        => $code,
			'message'     => $message,
			'remediation' => $remediation,
		);
	}

	/**
	 * @param list<DiagnosticRow>|null $results
	 * @return DiagnosticRun
	 */
	public static function diagnostic_run( float $completed_at = 1000.0, ?array $results = null, bool $partial = false, ?string $partial_reason = null ): array {
		return array(
			'completed_at'        => $completed_at,
			'implementation'      => str_repeat( 'a', 64 ),
			'credential_selected' => true,
			'repository_selected' => true,
			'partial'             => $partial,
			'partial_reason'      => $partial_reason,
			'results'             => $results ?? array( self::diagnostic_row() ),
		);
	}

	/**
	 * Build an in-memory WebhookStateStore backed by a caller-resettable storage array.
	 *
	 * @param array{exists: bool, value: mixed}|null $storage
	 * @param-out array{exists: bool, value: mixed}  $storage
	 */
	public static function in_memory_webhook_store( ?array &$storage = null ): WebhookStateStore {
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		return new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage = array(
					'exists' => true,
					'value'  => $replacement,
				);
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
	}

	public static function addon_registry( AdminAddOnTab ...$tabs ): AdminAddOnRegistry {
		$addons = new AdminAddOnRegistry();
		foreach ( $tabs as $tab ) {
			$addons->register( $tab );
		}
		return $addons;
	}

	public static function addon_tab( string $slug, string $key, string $label, ?ExtensionMetadata $extension = null ): AdminAddOnTab {
		return new AdminAddOnTab( $slug, $key, $label, static fn (): never => throw new \RuntimeException( 'A passive observation may not render add-ons.' ), extension: $extension );
	}

	/** @return array<string, mixed> */
	public static function decode_json( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		Assert::assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $actual
	 * @param array<string, mixed> $expected
	 */
	public static function assert_fields( array $actual, array $expected, string $prefix = '' ): void {
		foreach ( $expected as $key => $value ) {
			$label = '' !== $prefix ? $prefix . '[' . $key . ']' : $key;
			Assert::assertArrayHasKey( $key, $actual, $label );
			Assert::assertSame( $value, $actual[ $key ], $label );
		}
	}

	/** @param array<string, mixed> $actual */
	public static function assert_assoc( array $actual, mixed ...$expected ): void {
		self::assert_fields( $actual, self::assoc( ...$expected ) );
	}

	/** @param list<string> $needles */
	public static function assert_none_contained( array $needles, string ...$haystacks ): void {
		foreach ( $needles as $needle ) {
			foreach ( $haystacks as $index => $haystack ) {
				Assert::assertStringNotContainsString( $needle, $haystack, 'haystack #' . $index . ': ' . $needle );
			}
		}
	}

	/** Write exact fixture bytes inside a disposable test directory. */
	public static function write_file( string $path, string $contents ): void {
		$directory = dirname( $path );
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable parent directory for an isolated test fixture.
			Assert::assertTrue( mkdir( $directory, 0700, true ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable native fixture bytes without WordPress filesystem bootstrap.
		Assert::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	/** Read exact local bytes for fixture/source boundary assertions. */
	public static function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test fixture or source bytes directly without WordPress filesystem indirection.
		$contents = file_get_contents( $path );
		Assert::assertIsString( $contents );
		return $contents;
	}
}
