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

	/** Current local credential-access generation. */
	public function current_generation(): int {
		return $this->all()['generation'];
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
	 *
	 * @param array<string, mixed> $result
	 */
	public function record( string $type, Package $package, ?string $profile_id, array $result ): void {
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

		$this->mutate(
			static function ( array $all ) use ( $key, $target, $profile, $normalized ): array {
				unset( $all['records'][ $key ] );
				$all['records'][ $key ] = $normalized + array(
					'target'  => $target,
					'profile' => $profile,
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

	/** Invalidate earlier checks after a credential profile is replaced or deleted. */
	public function bump_profile_generation( string $provider, string $profile_id ): void {
		$this->require_provider( $provider );
		$this->require_profile_id( $profile_id );
		$this->bump_generation();
	}

	/** Invalidate public checks when the provider default lookup credential changes. */
	public function bump_provider_generation( string $provider ): void {
		$this->require_provider( $provider );
		$this->bump_generation();
	}

	/**
	 * Format the closed Switch to releases disclosure heading summary using WordPress's site date format.
	 *
	 * @param StoredSwitchCheckRecord $record
	 * @return array{text: string, html: string, date_text: string, datetime_iso: string}
	 */
	public static function format_closed_summary( array $record ): array {
		$timestamp    = $record['checked_at'];
		$date_format  = ( function_exists( __NAMESPACE__ . '\\get_option' ) || function_exists( 'get_option' ) )
			? get_option( 'date_format', 'M j, Y' )
			: 'M j, Y';
		$format       = is_string( $date_format ) && '' !== trim( $date_format ) ? $date_format : 'M j, Y';
		$date_text    = ( function_exists( __NAMESPACE__ . '\\wp_date' ) || function_exists( 'wp_date' ) )
			? (string) wp_date( $format, $timestamp )
			: gmdate( $format, $timestamp );
		$datetime_iso = gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
		$passed       = $record['passed_count'];
		$total        = $record['total_count'];

		$text = sprintf(
			/* translators: 1: number of passing release readiness gates, 2: total number of gates (8), 3: site-formatted check date. */
			__( '%1$d of %2$d ready · checked %3$s', 'ran-booster' ),
			$passed,
			$total,
			$date_text
		);
		$html = sprintf(
			/* translators: 1: number of passing release readiness gates, 2: total number of gates (8), 3: site-formatted check date. */
			esc_html__( '%1$d of %2$d ready · checked %3$s', 'ran-booster' ),
			$passed,
			$total,
			'<time datetime="' . esc_attr( $datetime_iso ) . '">' . esc_html( $date_text ) . '</time>'
		);

		return array(
			'text'         => $text,
			'html'         => $html,
			'date_text'    => $date_text,
			'datetime_iso' => $datetime_iso,
		);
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

	private function bump_generation(): void {
		$this->mutate(
			static function ( array $all ): array {
				if ( $all['generation'] >= PHP_INT_MAX ) {
					$all['records']    = array();
					$all['generation'] = 1;

					return $all;
				}
				++$all['generation'];

				return $all;
			}
		);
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
			'records'    => array(),
			'generation' => 0,
		);
	}

	/** @param array<string, mixed> $records */
	protected function write_option( array $records ): bool {
		return update_option( self::OPTION_NAME, $records, false );
	}

	/** @return array{records: array<array-key, mixed>, generation: int} */
	private function all(): array {
		$value = $this->read_option();

		return array(
			'records'    => is_array( $value['records'] ?? null ) ? $value['records'] : array(),
			'generation' => is_int( $value['generation'] ?? null ) && $value['generation'] >= 0 ? $value['generation'] : 0,
		);
	}

	/** @param array<string, mixed> $all */
	private function persist( array $all ): void {
		if ( ! $this->write_option( $all ) && $all !== $this->all() ) {
			throw new RuntimeException( 'Booster could not save switch-to-releases check evidence.' );
		}
	}

	/** @param callable(array<string, mixed>): array<string, mixed> $mutation */
	private function mutate( callable $mutation ): void {
		if ( ! $this->acquire_mutation_lock() ) {
			throw new RuntimeException( 'Booster could not coordinate switch-to-releases check evidence.' );
		}

		try {
			$this->persist( $mutation( $this->all() ) );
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
		$all                 = $this->all();
		$evidence_generation = $this->branch_check_evidence?->current_generation() ?? 0;

		return hash(
			'sha256',
			implode(
				"\0",
				array(
					$provider,
					$profile,
					(string) $all['generation'],
					(string) $evidence_generation,
				)
			)
		);
	}

	private function require_provider( string $provider ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9-]{0,31}$/D', $provider ) ) {
			throw new RuntimeException( 'Booster cannot update switch-to-releases check evidence for this provider.' );
		}
	}

	private function require_profile_id( string $profile_id ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $profile_id ) ) {
			throw new RuntimeException( 'Booster cannot update switch-to-releases check evidence for this profile.' );
		}
	}
}
