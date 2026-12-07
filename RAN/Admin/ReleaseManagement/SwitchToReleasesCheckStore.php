<?php

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use InvalidArgumentException;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\AdoptionIdentity;
use RAN\Package;
use RAN\PackageSource;
use RuntimeException;

/**
 * Bounded, non-secret store for the last Switch to releases readiness check per Branch package (#1476).
 * Kept results are historical observations used to render the panel immediately without remote requests;
 * they never authorize a switch or mutate package state.
 *
 * @phpstan-type SwitchGateState 'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral'
 * @phpstan-type SwitchGateRow array{
 *   key: string,
 *   label: string,
 *   state: SwitchGateState,
 *   passed: bool,
 *   message: string,
 *   fix_url: ?string,
 *   fix_label: ?string
 * }
 * @phpstan-type StoredSwitchCheckRecord array{
 *   checked_at: int,
 *   channel: 'stable'|'prerelease',
 *   release_tag: string,
 *   release_version: string,
 *   passed_count: int,
 *   total_count: int,
 *   is_ready: bool,
 *   gates: list<SwitchGateRow>
 * }
 */
class SwitchToReleasesCheckStore {

	public const OPTION_NAME = 'ran_booster_switch_to_releases_check';

	private const MAX_RECORDS = 200;

	/**
	 * Exact ordered release readiness gate keys for the switch_panel surface (#965, #1476).
	 *
	 * @var list<string>
	 */
	public const GATE_KEYS = array(
		'repository_access',
		'installed_identity',
		'published_releases',
		'single_zip',
		'zip_folder',
		'update_uri_header',
		'version_header',
		'site_compatibility',
	);

	/** @var list<SwitchGateState> */
	private const GATE_STATES = array(
		'is-ok',
		'is-warning',
		'is-error',
		'is-pending',
		'is-neutral',
	);

	public function __construct(
		private ?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null
	) {
	}

	/**
	 * Capture the pre-remote target and credential/profile generation fingerprints so a
	 * concurrent target or credential change during a live check cannot stamp new context
	 * onto an observation made under the earlier state.
	 *
	 * @return array{target: string, profile: string}|null
	 */
	public function capture_context( string $type, Package $package, ?string $profile_id ): ?array {
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			return null;
		}
		try {
			$this->key( $type, $package );

			return array(
				'target'  => $this->target_fingerprint( $package ),
				'profile' => $this->profile_fingerprint( $package, $profile_id ),
			);
		} catch ( RuntimeException ) {
			return null;
		}
	}

	/**
	 * Return the kept switch-to-releases check record when it still matches the package target
	 * and credential context, or null when absent, invalid, or invalidated.
	 *
	 * @return StoredSwitchCheckRecord|null
	 */
	public function find( string $type, Package $package, ?string $profile_id ): ?array {
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			return null;
		}
		try {
			$key             = $this->key( $type, $package );
			$expected_target = $this->target_fingerprint( $package );
		} catch ( RuntimeException ) {
			return null;
		}

		$record = $this->all()['records'][ $key ] ?? null;
		if ( ! is_array( $record )
			|| ! is_string( $record['target'] ?? null )
			|| ! is_string( $record['profile'] ?? null )
			|| ! hash_equals( $expected_target, $record['target'] )
			|| ! hash_equals( $this->profile_fingerprint( $package, $profile_id ), $record['profile'] ) ) {
			return null;
		}

		return self::normalize_record( $record );
	}

	/**
	 * Persist the latest switch-to-releases check result for a Branch package.
	 * When $expected_context is supplied from before the remote check, skips persistence
	 * if the target or credential/profile generation changed while the check was running.
	 *
	 * @param array<string, mixed>                         $result
	 * @param array{target: string, profile: string}|null  $expected_context
	 */
	public function record( string $type, Package $package, ?string $profile_id, array $result, ?array $expected_context = null ): void {
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			throw new InvalidArgumentException( 'Switch-to-releases checks can only be stored for Branch packages.' );
		}

		$normalized = self::normalize_record( $result );
		if ( null === $normalized ) {
			throw new InvalidArgumentException( 'The switch-to-releases check record is invalid.' );
		}

		$key     = $this->key( $type, $package );
		$target  = $this->target_fingerprint( $package );
		$profile = $this->profile_fingerprint( $package, $profile_id );
		if ( null !== $expected_context && ! self::context_matches( $expected_context, $target, $profile ) ) {
			return;
		}

		$this->mutate(
			function ( array $all ) use ( $key, $package, $profile_id, $expected_context, $normalized ): ?array {
				$current_target  = $this->target_fingerprint( $package );
				$current_profile = $this->profile_fingerprint( $package, $profile_id );
				if ( null !== $expected_context && ! self::context_matches( $expected_context, $current_target, $current_profile ) ) {
					return null;
				}
				unset( $all['records'][ $key ] );
				$all['records'][ $key ] = $normalized + array(
					'target'  => $current_target,
					'profile' => $current_profile,
				);
				$overflow               = count( $all['records'] ) - self::MAX_RECORDS;
				if ( $overflow > 0 ) {
					$all['records'] = array_slice( $all['records'], $overflow, null, true );
				}

				return $all;
			}
		);
	}

	/** Clear kept check state when a package switches source or its lifecycle ends. */
	public function clear( string $type, Package $package ): void {
		$this->clear_identity(
			$type,
			(string) $package->get_identifier(),
			AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' )
		);
	}

	/** Remove only the departed adoption's kept check; credential generations are unchanged. */
	public function clear_identity( string $type, string $identifier, string $token ): void {
		AdoptionIdentity::parse( $token );
		$this->mutate(
			static function ( array $all ) use ( $type, $identifier, $token ): array {
				unset( $all['records'][ hash( 'sha256', $type . "\0" . $identifier . "\0" . $token ) ] );

				return $all;
			}
		);
	}

	/**
	 * Format the closed Switch to releases disclosure heading summary using WordPress's site date format.
	 *
	 * @param StoredSwitchCheckRecord $record
	 */
	public static function format_closed_summary( array $record ): string {
		$timestamp   = $record['checked_at'];
		$date_format = get_option( 'date_format', 'M j, Y' );
		$format      = is_string( $date_format ) && '' !== trim( $date_format ) ? $date_format : 'M j, Y';
		$date_text   = (string) wp_date( $format, $timestamp );

		return sprintf(
			/* translators: 1: number of passing release readiness gates, 2: total number of gates (8), 3: site-formatted check date. */
			__( '%1$d of %2$d ready · checked %3$s', 'ran-booster' ),
			$record['passed_count'],
			$record['total_count'],
			$date_text
		);
	}

	/**
	 * Format the checked release tag or version label for a Switch to releases check record.
	 *
	 * @param StoredSwitchCheckRecord $record
	 */
	public static function format_release_line( array $record ): string {
		$release_ref = '' !== $record['release_tag'] ? $record['release_tag'] : $record['release_version'];

		return '' !== $release_ref
			/* translators: %s: release tag or version checked, for example v1.2.0. */
			? sprintf( __( 'Checked release %s', 'ran-booster' ), $release_ref )
			: '';
	}

	/**
	 * Validate and normalize a raw stored or incoming check payload.
	 * Warnings are never stored or returned.
	 *
	 * @return StoredSwitchCheckRecord|null
	 */
	public static function normalize_record( mixed $record ): ?array {
		if ( ! is_array( $record ) ) {
			return null;
		}
		$checked_at = $record['checked_at'] ?? null;
		if ( ! is_int( $checked_at ) || $checked_at <= 0 ) {
			return null;
		}
		$channel = $record['channel'] ?? null;
		if ( ! is_string( $channel ) || ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return null;
		}
		$release_tag     = self::bounded_text( $record['release_tag'] ?? '', 128, true );
		$release_version = self::bounded_text( $record['release_version'] ?? '', 64, true );
		if ( null === $release_tag || null === $release_version ) {
			return null;
		}

		$raw_gates = $record['gates'] ?? null;
		if ( ! is_array( $raw_gates ) || count( self::GATE_KEYS ) !== count( $raw_gates ) ) {
			return null;
		}

		$gates        = array();
		$passed_count = 0;
		$index        = 0;
		foreach ( $raw_gates as $raw_gate ) {
			if ( ! is_array( $raw_gate ) ) {
				return null;
			}
			$expected_key = self::GATE_KEYS[ $index ] ?? null;
			$key          = $raw_gate['key'] ?? null;
			$state        = $raw_gate['state'] ?? null;
			$passed       = $raw_gate['passed'] ?? null;
			$label        = self::bounded_text( $raw_gate['label'] ?? null, 160, false );
			$message      = self::bounded_text( $raw_gate['message'] ?? null, 512, false );
			$fix_url      = null === ( $raw_gate['fix_url'] ?? null ) ? null : self::bounded_text( $raw_gate['fix_url'], 512, false );
			$fix_label    = null === ( $raw_gate['fix_label'] ?? null ) ? null : self::bounded_text( $raw_gate['fix_label'], 120, false );

			if ( null === $expected_key
				|| ! is_string( $key )
				|| $key !== $expected_key
				|| ! is_string( $state )
				|| ! in_array( $state, self::GATE_STATES, true )
				|| ! is_bool( $passed )
				|| ( $passed && 'is-ok' !== $state )
				|| null === $label
				|| null === $message
				|| ( null !== ( $raw_gate['fix_url'] ?? null ) && null === $fix_url )
				|| ( null !== ( $raw_gate['fix_label'] ?? null ) && null === $fix_label ) ) {
				return null;
			}

			if ( $passed ) {
				++$passed_count;
			}

			$gates[] = array(
				'key'       => $key,
				'label'     => $label,
				'state'     => $state,
				'passed'    => $passed,
				'message'   => $message,
				'fix_url'   => $fix_url,
				'fix_label' => $fix_label,
			);
			++$index;
		}

		$total_count = count( self::GATE_KEYS );

		return array(
			'checked_at'      => $checked_at,
			'channel'         => $channel,
			'release_tag'     => $release_tag,
			'release_version' => $release_version,
			'passed_count'    => $passed_count,
			'total_count'     => $total_count,
			'is_ready'        => $passed_count === $total_count,
			'gates'           => $gates,
		);
	}

	private static function bounded_text( mixed $value, int $max_bytes, bool $allow_empty ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( '' === $value ) {
			return $allow_empty ? '' : null;
		}
		if ( strlen( $value ) > $max_bytes || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return null;
		}

		return $value;
	}

	/** @param array{target: string, profile: string} $expected */
	private static function context_matches( array $expected, string $target, string $profile ): bool {
		return hash_equals( $expected['target'], $target ) && hash_equals( $expected['profile'], $profile );
	}

	/** @return array<array-key, mixed> */
	protected function read_option(): array {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION_NAME, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$value = get_option( self::OPTION_NAME, array() );

		return is_array( $value ) ? $value : array(
			'records' => array(),
		);
	}

	/** @param array<string, mixed> $records */
	protected function write_option( array $records ): bool {
		return update_option( self::OPTION_NAME, $records, false );
	}

	/** @return array{records: array<array-key, mixed>} */
	private function all(): array {
		$value = $this->read_option();

		return array(
			'records' => is_array( $value['records'] ?? null ) ? $value['records'] : array(),
		);
	}

	/** @param array<string, mixed> $all */
	private function persist( array $all ): void {
		if ( ! $this->write_option( $all ) && $all !== $this->all() ) {
			throw new RuntimeException( 'Booster could not save switch-to-releases check evidence.' );
		}
	}

	/** @param callable(array{records: array<array-key, mixed>}): ?array<string, mixed> $mutation */
	private function mutate( callable $mutation ): void {
		if ( ! $this->acquire_mutation_lock() ) {
			throw new RuntimeException( 'Booster could not coordinate switch-to-releases check evidence.' );
		}

		try {
			$updated = $mutation( $this->all() );
			if ( null !== $updated ) {
				$this->persist( $updated );
			}
		} finally {
			if ( ! $this->release_mutation_lock() ) {
				throw new RuntimeException( 'Booster could not release the switch-to-releases check evidence lock.' );
			}
		}
	}

	protected function acquire_mutation_lock(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local advisory lock serializes one option mutation.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', self::mutation_lock_name() ) );

		return '' === trim( (string) ( $wpdb->last_error ?? '' ) ) && '1' === (string) $result;
	}

	protected function release_mutation_lock(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local advisory lock has no persistent cacheable state.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::mutation_lock_name() ) );

		return '' === trim( (string) ( $wpdb->last_error ?? '' ) ) && '1' === (string) $result;
	}

	private static function mutation_lock_name(): string {
		global $wpdb;
		$options = is_object( $wpdb ) && isset( $wpdb->options ) ? (string) $wpdb->options : 'tests';

		return 'ran_booster_switch_check_' . substr( hash( 'sha256', $options ), 0, 32 );
	}

	private function key( string $type, Package $package ): string {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! is_string( $package->get_identifier() ) ) {
			throw new RuntimeException( 'Booster cannot save switch-to-releases check evidence for this package.' );
		}

		return hash(
			'sha256',
			$type . "\0" . $package->get_identifier() . "\0" . ( AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' ) )
		);
	}

	/**
	 * What a switch-to-releases check observed: adoption identity, source, provider, repository,
	 * privacy flag, credential ID, and subdirectory. Any change invalidates the kept result.
	 */
	private function target_fingerprint( Package $package ): string {
		$reference = $package->get_repository()->reference;

		return hash(
			'sha256',
			implode(
				"\0",
				array(
					AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' ),
					(string) $package->get_source()->value,
					(string) $package->get_provider_code(),
					(string) $reference->provider_repository_id,
					(string) $reference->locator,
					$reference->private ? '1' : '0',
					(string) $reference->credential_id,
					(string) $package->get_subdirectory(),
				)
			)
		);
	}

	private function profile_fingerprint( Package $package, ?string $profile_id ): string {
		$provider            = (string) $package->get_provider_code();
		$anonymous           = null === $profile_id || '' === $profile_id;
		$profile             = $anonymous ? 'anonymous:' : 'profile:' . $profile_id;
		$evidence_generation = $this->branch_check_evidence?->current_generation() ?? 0;

		return hash(
			'sha256',
			implode(
				"\0",
				array(
					$provider,
					$profile,
					(string) $evidence_generation,
				)
			)
		);
	}
}
