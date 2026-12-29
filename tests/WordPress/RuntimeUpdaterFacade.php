<?php
/**
 * In-memory RepositoryReleaseNativeTarget test double for managed release runtime tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;

/** Simulates a native release updater target with configurable registration, refresh, and diagnostics outcomes. */
final class RuntimeUpdaterFacade implements RepositoryReleaseNativeTarget {

	private bool $registered            = false;
	private bool $diagnostics_fail      = false;
	private int $refreshes              = 0;
	private bool $refresh_succeeds      = true;
	private bool $registration_succeeds = true;
	private bool $refresh_fails         = false;

	/**
	 * @param array<array-key, mixed> $target
	 * @param array<string, mixed>    $diagnostics
	 */
	public function __construct( private array $target = array(), private array $diagnostics = array() ) {}

	public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
		return 'github' === $runtime_provider && '123456789' === $repository_identity && 'stable' === $channel;
	}

	public function register(): bool {
		$this->registered = true;
		return $this->registration_succeeds;
	}

	public function refresh(): bool {
		if ( $this->refresh_fails ) {
			throw new \RuntimeException( 'refresh failed' );
		}
		++$this->refreshes;
		return $this->refresh_succeeds;
	}

	public function fail_registration(): void {
		$this->registration_succeeds = false;
	}

	public function reject_refresh(): void {
		$this->refresh_succeeds = false;
	}

	public function fail_refresh(): void {
		$this->refresh_fails = true;
	}

	public function refreshes(): int {
		return $this->refreshes;
	}

	/** @param array<string, mixed> $diagnostics */
	public function replace_diagnostics( array $diagnostics ): void {
		$this->diagnostics = $diagnostics;
	}

	public function fail_diagnostics(): void {
		$this->diagnostics_fail = true;
	}

	/** @return array<array-key, mixed> */
	public function diagnostics(): array {
		if ( $this->diagnostics_fail ) {
			throw new \RuntimeException( 'diagnostics failed' );
		}
		return array( 'registered' => $this->registered )
			+ $this->diagnostics
			+ array(
				'selection_fixed'  => true,
				'selected_version' => 'test-runtime',
				'state'            => 'idle',
			)
			+ $this->target;
	}

	public function status(): RepositoryReleaseNativeTargetStatus {
		$d = $this->diagnostics();
		$v = is_array( $d['candidate_validation'] ?? null ) ? $d['candidate_validation'] : array();
		$s = $d['state'] ?? null;
		return new RepositoryReleaseNativeTargetStatus(
			true === ( $d['registered'] ?? null ) && true === ( $d['selection_fixed'] ?? null ) && is_string( $d['selected_version'] ?? null ) && '' !== $d['selected_version'] && is_string( $s ) && '' !== $s && 'inactive' !== $s,
			is_string( $d['offered_version'] ?? null ) ? $d['offered_version'] : '',
			is_string( $d['version_relationship'] ?? null ) ? $d['version_relationship'] : '',
			is_int( $d['last_check'] ?? null ) ? $d['last_check'] : null,
			in_array( $s, array( 'error', 'failed' ), true ) && is_string( $d['code'] ?? null ) ? $d['code'] : '',
			is_string( $v['code'] ?? null ) ? $v['code'] : '',
			is_string( $v['release_tag'] ?? null ) ? $v['release_tag'] : '',
			is_string( $v['release_version'] ?? null ) ? $v['release_version'] : '',
			is_string( $v['package_header_version'] ?? null ) ? $v['package_header_version'] : ''
		);
	}
}
