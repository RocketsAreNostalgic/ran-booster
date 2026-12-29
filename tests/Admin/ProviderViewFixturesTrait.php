<?php
/**
 * Shared one-way fixture builders and isolated WordPress escaping probe runner for provider view tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Assert;

/** Pure fixture builders and isolated WP escaping probe helper shared across provider admin view tests. */
trait ProviderViewFixturesTrait {

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected static function default_list_state( array $overrides = array() ): array {
		return array_merge(
			array(
				'search'   => '',
				'kind'     => '',
				'scope'    => '',
				'status'   => '',
				'orderby'  => 'name',
				'order'    => 'asc',
				'paged'    => 1,
				'per_page' => 20,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed>|null $usage
	 * @param array<string, mixed>|null $expiry_status
	 * @param array<string, mixed>      $overrides
	 * @return array<string, mixed>
	 */
	protected static function credential_profile_fixture(
		string $id,
		string $label,
		string $kind = 'token',
		bool $constant = false,
		?array $usage = null,
		?array $expiry_status = null,
		array $overrides = array()
	): array {
		return array_merge(
			array(
				'id'            => $id,
				'label'         => $label,
				'kind'          => $kind,
				'configuration' => array(),
				'configured'    => true,
				'source'        => $constant ? 'constant' : 'file',
				'immutable'     => $constant,
				'editable'      => ! $constant,
				'usage'         => $usage ?? array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
			null !== $expiry_status ? array( 'expiry_status' => $expiry_status ) : array(),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed>|null $usage
	 * @param array<string, mixed>      $overrides
	 * @return array<string, mixed>
	 */
	protected static function webhook_profile_fixture(
		string $id,
		string $label = 'Webhook',
		string $scope = 'repository',
		string $target = 'acme/plugin',
		?string $authority_id = null,
		?string $origin = null,
		bool $constant = false,
		?bool $retired = null,
		?array $usage = null,
		array $overrides = array()
	): array {
		return array_merge(
			array(
				'id'         => $id,
				'label'      => $label,
				'scope'      => $scope,
				'target'     => $target,
				'configured' => true,
				'source'     => $constant ? 'constant' : 'file',
				'immutable'  => $constant,
				'editable'   => ! $constant,
			),
			null !== $authority_id ? array( 'authority_id' => $authority_id ) : array(),
			null !== $origin ? array( 'origin' => $origin ) : array(),
			null !== $retired ? array( 'retired' => $retired ) : array(),
			null !== $usage ? array( 'usage' => $usage ) : array(),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected static function webhook_scope_fixture( string $code = 'repository', array $overrides = array() ): array {
		$defaults = match ( $code ) {
			'owner' => array(
				'code'               => 'owner',
				'label'              => 'Owner',
				'requires_target'    => true,
				'target_label'       => 'Owner',
				'target_placeholder' => 'owner',
				'description'        => 'Choose a managed owner.',
			),
			'site'  => array(
				'code'               => 'site',
				'label'              => 'Site-wide',
				'requires_target'    => false,
				'target_label'       => '',
				'target_placeholder' => '',
				'description'        => '',
			),
			default => array(
				'code'               => 'repository',
				'label'              => 'Repository',
				'requires_target'    => true,
				'target_label'       => 'Repository',
				'target_placeholder' => 'owner/repo',
				'description'        => 'Choose a managed repository.',
			),
		};

		return array_merge( $defaults, $overrides );
	}

	/**
	 * @param list<string>               $reason_codes
	 * @param list<array<string, mixed>> $repositories
	 * @return array<string, mixed>
	 */
	protected static function webhook_readiness_fixture(
		string $status,
		string $callback_url,
		array $reason_codes = array(),
		array $repositories = array()
	): array {
		return array(
			'site'         => array(
				'status'       => $status,
				'reason_codes' => $reason_codes,
				'callback_url' => $callback_url,
			),
			'repositories' => $repositories,
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected static function readiness_repo_fixture(
		string $repository,
		?string $repository_id,
		string $coverage = 'shared',
		?string $provider_code = null,
		?string $verified_secret_id = null,
		?bool $verified = null,
		?string $last_verified_at = null,
		bool $with_empty_reasons = false,
		array $overrides = array()
	): array {
		return array_merge(
			array(
				'repository'            => $repository,
				'repository_id'         => $repository_id,
				'local_secret_coverage' => $coverage,
			),
			null !== $provider_code ? array( 'provider_code' => $provider_code ) : array(),
			$with_empty_reasons ? array( 'reason_codes' => array() ) : array(),
			null !== $verified_secret_id ? array(
				'last_verified_at'        => $last_verified_at ?? '2026-12-05T10:00:00Z',
				'last_verified_secret_id' => $verified_secret_id,
			) : array(),
			null !== $verified ? array(
				'last_verified_at' => $last_verified_at,
				'verified'         => $verified,
			) : array(),
			$overrides
		);
	}

	/**
	 * Runs a PHP snippet in a fresh child process so WordPress-faithful esc_html()/esc_attr()
	 * (double_encode = false) can be exercised without colliding with loaded test stubs.
	 *
	 * @param list<string> $arguments
	 * @return array<string, mixed>
	 */
	protected static function run_wp_escaping_probe( string $probe, array $arguments ): array {
		$repo_root = dirname( __DIR__, 2 );
		$code      = str_starts_with( $probe, "<?php\n" ) ? substr( $probe, strlen( "<?php\n" ) ) : $probe;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful escaping (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array_merge(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $code, '--' ),
				$arguments
			),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		Assert::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[2] );
		Assert::assertSame( 0, proc_close( $process ), (string) $stderr );

		$decoded = json_decode( (string) $stdout, true, 16, JSON_THROW_ON_ERROR );
		Assert::assertIsArray( $decoded );

		return $decoded;
	}
}
