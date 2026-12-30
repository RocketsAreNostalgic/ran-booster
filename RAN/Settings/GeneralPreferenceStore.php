<?php
/**
 * Site-wide non-secret preferences shared across Settings and Core policies.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Settings;

use RAN\PackageArtifactLimit;

/** Fixed non-secret site preferences shared by Settings and Core policies. */
final class GeneralPreferenceStore {

	public const OPTION_NAME = 'ran_booster_general_settings';

	/** Non-autoloaded option recording whether Overview opens in onboarding or dashboard mode. */
	public const OVERVIEW_PRESENTATION_OPTION = 'ran_booster_overview_presentation';

	private const BYTES_PER_MIB = 1024 * 1024;

	private const SCOPES = array(
		'hide_github'                  => array( 'hide_github' ),
		'self_update_discovery'        => array( 'self_update_discovery' ),
		'numeric'                      => array( 'history_rows', 'history_days', 'max_download_bytes' ),
		'branch_sources'               => array( 'branch_sources' ),
		'mutable_release_auto_updates' => array( 'mutable_release_auto_updates' ),
		'deployment_failure_emails'    => array( 'deployment_failure_emails' ),
		'security_advisories'          => array( 'security_advisories' ),
	);

	/**
	 * Scopes added after documents were already saved. Each holds one field of the same name and is
	 * saved only on its own, never by an all-fields save. A document without its counter is still
	 * valid: the counter starts at zero.
	 */
	private const LATER_SCOPES         = array( 'branch_sources', 'mutable_release_auto_updates', 'deployment_failure_emails', 'security_advisories' );
	private const ADDRESS_BOUND_SCOPES = array( 'branch_sources', 'mutable_release_auto_updates' );

	private const DEFAULTS = array(
		'hide_github'                  => false,
		'self_update_discovery'        => true,
		'history_rows'                 => 2000,
		'history_days'                 => 30,
		'max_download_bytes'           => PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES,
		'branch_sources'               => false,
		'mutable_release_auto_updates' => false,
		'deployment_failure_emails'    => true,
		'security_advisories'          => true,
	);

	/** @return array{exists:bool,token:string,malformed:bool} */
	public function snapshot(): array {
		return $this->snapshot_for_state( $this->read_option( true ) );
	}

	/** @return array<string,array{value:bool|int,source:'default'|'saved'|'code',locked:bool,error:?string}> */
	public function projection( bool $fresh = false, bool $include_advisories = false ): array {
		return $this->projection_for_state( $this->read_option( $fresh ), $include_advisories );
	}

	/** @return array{fields:array<string,array{value:bool|int,source:'default'|'saved'|'code',locked:bool,error:?string}>,token:string,tokens:array<string,string>,malformed:bool} */
	public function view_snapshot(): array {
		$state    = $this->read_option( true );
		$snapshot = $this->snapshot_for_state( $state );

		return array(
			'fields'    => $this->projection_for_state( $state, true ),
			'token'     => $snapshot['token'],
			'tokens'    => $this->scope_tokens( $state ),
			'malformed' => $snapshot['malformed'],
		);
	}

	/**
	 * @param array{exists:bool,value:mixed,token:string} $state
	 * @return array<string,array{value:bool|int,source:'default'|'saved'|'code',locked:bool,error:?string}>
	 */
	private function projection_for_state( array $state, bool $include_advisories = false ): array {
		$projection = $this->project( is_array( $state['value'] ) ? $state['value'] : array(), $include_advisories );
		if ( $state['exists'] && ! is_array( $state['value'] ) ) {
			foreach ( $projection as &$field ) {
				if ( 'code' !== $field['source'] ) {
					$field['error'] = 'invalid_saved';
				}
			}
			unset( $field );
		}
		return $projection;
	}

	/**
	 * @param array{exists:bool,value:mixed,token:string} $state
	 * @return array{exists:bool,token:string,malformed:bool}
	 */
	private function snapshot_for_state( array $state ): array {
		return array(
			'exists'    => $state['exists'],
			'token'     => $state['token'],
			'malformed' => $state['exists'] && ( ! is_array( $state['value'] ) || null === $this->revisions( $state['value'] ) ),
		);
	}

	/** @param array{exists:bool,value:mixed,token:string} $state
	 * @return array<string,string>
	 */
	private function scope_tokens( array $state ): array {
		$document  = is_array( $state['value'] ) ? $state['value'] : array();
		$revisions = $this->revisions( $document );
		$tokens    = array();
		foreach ( self::SCOPES as $scope => $keys ) {
			$raw = array();
			foreach ( $keys as $key ) {
				$raw[] = array( array_key_exists( $key, $document ), $document[ $key ] ?? null );
			}
			$tokens[ $scope ] = hash( 'sha256', $this->serialized( array( $scope, $raw, $revisions[ $scope ] ?? null, $state['exists'] && ! is_array( $state['value'] ) ) ) );
		}
		return $tokens;
	}

	/**
	 * Every current scope counter must be present and valid. A counter for a scope this
	 * runtime does not know is written by a newer Booster: it is validated like the
	 * known ones, returned, and so written back unchanged by every save.
	 *
	 * @param array<string,mixed> $document
	 * @return array<string,int>|null
	 */
	private function revisions( array $document ): ?array {
		$required = array_diff_key( self::SCOPES, array_flip( self::LATER_SCOPES ) );
		if ( ! array_key_exists( '_revisions', $document ) ) {
			return array_fill_keys( array_keys( $required ), 0 );
		}
		$revisions = $document['_revisions'];
		if ( ! is_array( $revisions ) || array_diff_key( $required, $revisions ) ) {
			return null;
		}
		foreach ( $revisions as $scope => $revision ) {
			if ( ! is_string( $scope ) || ! is_int( $revision ) || $revision < 0 ) {
				return null;
			}
		}
		return $revisions;
	}

	public function history_rows(): ?int {
		return $this->saved_integer( 'history_rows', 200, 100000 );
	}

	public function history_days(): ?int {
		return $this->saved_integer( 'history_days', 1, 365 );
	}

	public function max_download_bytes(): ?int {
		return $this->saved_integer( 'max_download_bytes', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES, PackageArtifactLimit::MAXIMUM_ARTIFACT_BYTES );
	}

	public function self_update_discovery( bool $fresh = false ): ?bool {
		$value = $this->saved_value( 'self_update_discovery', $fresh );
		return is_bool( $value ) ? $value : null;
	}

	/** Whether automatic updates are allowed for mutable/unlocked releases (Off by default on every environment; overridable via RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES). */
	public function allows_mutable_release_auto_updates( bool $fresh = false ): bool {
		if ( defined( 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES' ) ) {
			return true === constant( 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES' );
		}

		return true === $this->projection( $fresh )['mutable_release_auto_updates']['value'];
	}

	/** Whether deployment failure email notifications are enabled (On by default; overridable via RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS). */
	public function deployment_failure_emails( bool $fresh = false ): bool {
		if ( defined( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ) ) {
			$value = constant( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' );
			return is_bool( $value ) ? $value : $this->boolean_default( 'deployment_failure_emails' );
		}
		$value = $this->saved_value( 'deployment_failure_emails', $fresh );
		return is_bool( $value ) ? $value : $this->boolean_default( 'deployment_failure_emails' );
	}

	/** Whether security advisory checks are enabled (On by default when Core updates are admitted; overridable via RAN_BOOSTER_ADVISORIES). */
	public function security_advisories( bool $fresh = false ): bool {
		if ( defined( 'RAN_BOOSTER_ADVISORIES' ) ) {
			return true === constant( 'RAN_BOOSTER_ADVISORIES' );
		}
		$value = $this->saved_value( 'security_advisories', $fresh );
		return is_bool( $value ) ? $value : $this->boolean_default( 'security_advisories' );
	}

	/**
	 * The management lock wrapper runs before the option lock. Its callback must run
	 * under the existing GitHub package range lock. The eligibility callback is a
	 * read-only current-management decision; false rejects hide=true as stale.
	 * @param array<string,mixed> $submitted
	 * @param callable(callable():string):string $with_management_admission_lock
	 * @param callable():bool $github_hide_eligible
	 * @return 'saved'|'unchanged'|'stale'|'invalid'|'failed'
	 */
	public function save( string $expected_token, array $submitted, callable $with_management_admission_lock, callable $github_hide_eligible, string $scope = 'all', bool $self_update_eligible = true ): string {
		if ( 'all' !== $scope && ! isset( self::SCOPES[ $scope ] ) ) {
			return 'invalid';
		}
		global $wpdb;
		if ( ! $this->begin_transaction( $wpdb ) ) {
			return 'failed';
		}
		try {
			return $this->outcome( $with_management_admission_lock( fn (): string => $this->save_locked( $wpdb, $expected_token, $submitted, $github_hide_eligible, $scope, $self_update_eligible ) ) );
		} catch ( \Throwable $exception ) {
			\RAN\Logging\BoosterLogger::log_exception(
				'General Settings could not be saved.',
				$exception,
				array(
					'operation' => 'save_' . $scope,
					'step'      => 'settings_save',
				)
			);
			return $this->finish( $wpdb, false, 'failed' );
		}
	}

	/**
	 * @param array<string,mixed> $submitted
	 * @param callable():bool $github_hide_eligible
	 * @return 'saved'|'unchanged'|'stale'|'invalid'|'failed'
	 */
	private function save_locked( mixed $wpdb, string $expected_token, array $submitted, callable $github_hide_eligible, string $scope, bool $self_update_eligible ): string {
		$state = $this->read_locked_option( $wpdb );
		if ( null === $state ) {
			return $this->finish( $wpdb, false, 'stale' );
		}
		$token = 'all' === $scope ? $state['token'] : $this->scope_tokens( $state )[ $scope ];
		if ( ! hash_equals( $token, $expected_token ) ) {
			return $this->finish( $wpdb, false, 'stale' );
		}
		if ( $state['exists'] && ! is_array( $state['value'] ) ) {
			return $this->finish( $wpdb, false, 'failed' );
		}
		$revisions = $this->revisions( is_array( $state['value'] ) ? $state['value'] : array() );
		if ( null === $revisions ) {
			return $this->finish( $wpdb, false, 'failed' );
		}
		$projection     = $this->project( is_array( $state['value'] ) ? $state['value'] : array(), true );
		$hide_eligible  = $github_hide_eligible();
		$editable       = array_keys( array_filter( $projection, static fn ( array $field ): bool => ! $field['locked'] ) );
		$hide_submitted = array_key_exists( 'hide_github', $submitted );
		if ( ! $hide_eligible ) {
			$editable = array_values( array_filter( $editable, static fn ( string $key ): bool => 'hide_github' !== $key ) );
			if ( $hide_submitted ) {
				return $this->finish( $wpdb, false, 'stale' );
			}
		}
		if ( ! $self_update_eligible ) {
			$editable = array_values( array_filter( $editable, static fn ( string $key ): bool => 'self_update_discovery' !== $key ) );
			if ( array_key_exists( 'self_update_discovery', $submitted ) ) {
				return $this->finish( $wpdb, false, 'invalid' );
			}
		}
		if ( 'all' === $scope ) {
			$editable = array_values( array_diff( $editable, self::LATER_SCOPES ) );
		} else {
			$editable = array_values( array_intersect( $editable, self::SCOPES[ $scope ] ) );
			if ( 'numeric' !== $scope && 1 !== count( $editable ) ) {
				return $this->finish( $wpdb, false, 'invalid' );
			}
		}
		$values = $this->parse_submission( $submitted, $editable );
		if ( null === $values ) {
			return $this->finish( $wpdb, false, 'invalid' );
		}
		$replacement = is_array( $state['value'] ) ? $state['value'] : array();
		foreach ( $values as $key => $value ) {
			if ( self::DEFAULTS[ $key ] === $value ) {
				unset( $replacement[ $key ] );
			} else {
				$replacement[ $key ] = $value;
			}
		}
		foreach ( array_intersect( self::ADDRESS_BOUND_SCOPES, array_keys( $values ) ) as $key ) {
			unset( $replacement[ $key . '_address' ] );
			if ( true === $values[ $key ] ) {
				$address = self::site_address();
				if ( '' === $address ) {
					return $this->finish( $wpdb, false, 'failed' );
				}
				$replacement[ $key . '_address' ] = $address;
			}
		}
		foreach ( 'all' === $scope ? array_diff( array_keys( self::SCOPES ), self::LATER_SCOPES ) : array( $scope ) as $changed_scope ) {
			$revision = $revisions[ $changed_scope ] ?? 0;
			if ( PHP_INT_MAX === $revision ) {
				return $this->finish( $wpdb, false, 'failed' );
			}
			$revisions[ $changed_scope ] = $revision + 1;
		}
		$replacement['_revisions'] = $revisions;
		if ( ! $this->write_locked_option( $wpdb, $state, $replacement ) ) {
			return $this->finish( $wpdb, false, 'failed' );
		}

		return $this->finish( $wpdb, true, 'saved' );
	}

	/**
	 * Called inside the confirmed GitHub-management transaction, before its COMMIT.
	 * It locks an absent option gap too, so a concurrent Save cannot insert hide=true.
	 * The caller must invalidate the WordPress option cache only after its outer
	 * transaction commits.
	 */
	public function clear_confirmed_github_hide_request(): bool {
		global $wpdb;
		$state = $this->read_locked_option( $wpdb );
		if ( null === $state || ! $state['exists'] ) {
			return null !== $state;
		}
		if ( ! is_array( $state['value'] ) ) {
			return false;
		}
		if ( true !== ( $state['value']['hide_github'] ?? null ) ) {
			return true;
		}
		$revisions = $this->revisions( $state['value'] );
		if ( null === $revisions ) {
			return false;
		}
		if ( PHP_INT_MAX === $revisions['hide_github'] ) {
			return false;
		}
		++$revisions['hide_github'];
		$replacement                = $state['value'];
		$replacement['hide_github'] = false;
		$replacement['_revisions']  = $revisions;

		return $this->write_locked_option( $wpdb, $state, $replacement );
	}

	/**
	 * @param array<string,mixed> $submitted
	 * @param list<string> $editable
	 * @return array<string,bool|int>|null
	 */
	public function parse_submission( array $submitted, array $editable ): ?array {
		$submitted = $this->normalize_download_mib_submission( $submitted, $editable );
		if ( null === $submitted ) {
			return null;
		}
		$keys = array_keys( $submitted );
		sort( $keys );
		$expected = $editable;
		sort( $expected );
		if ( $keys !== $expected ) {
			return null;
		}
		$parsed = array();
		foreach ( $editable as $key ) {
			$value = $submitted[ $key ];
			if ( in_array( $key, array( 'hide_github', 'self_update_discovery', 'branch_sources', 'mutable_release_auto_updates', 'deployment_failure_emails', 'security_advisories' ), true ) ) {
				if ( ! is_string( $value ) || ! in_array( $value, array( '0', '1' ), true ) ) {
					return null;
				}
				$parsed[ $key ] = '1' === $value;
				continue;
			}
			if ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)\z/D', $value ) ) {
				return null;
			}
			$integer = filter_var( $value, FILTER_VALIDATE_INT );
			if ( false === $integer || ! is_int( $integer ) || ! $this->valid_integer( $key, $integer ) ) {
				return null;
			}
			$parsed[ $key ] = $integer;
		}

		return $parsed;
	}

	/**
	 * The Settings form accepts a decimal MiB value while the durable preference
	 * remains the established integer byte limit.
	 *
	 * @param array<string,mixed> $submitted
	 * @param list<string> $editable
	 * @return array<string,mixed>|null
	 */
	private function normalize_download_mib_submission( array $submitted, array $editable ): ?array {
		if ( ! in_array( 'max_download_bytes', $editable, true ) || ! array_key_exists( 'max_download_mib', $submitted ) ) {
			return $submitted;
		}
		if ( array_key_exists( 'max_download_bytes', $submitted ) || ! is_string( $submitted['max_download_mib'] ) ) {
			return null;
		}
		$bytes = $this->mib_to_bytes( $submitted['max_download_mib'] );
		if ( null === $bytes ) {
			return null;
		}
		unset( $submitted['max_download_mib'] );
		$submitted['max_download_bytes'] = (string) $bytes;
		return $submitted;
	}

	private function mib_to_bytes( string $value ): ?int {
		if ( 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)(?:\.[0-9]{1,20})?\z/D', $value ) ) {
			return null;
		}
		$mib = (float) $value;
		if ( ! is_finite( $mib ) || $mib < ( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES / self::BYTES_PER_MIB ) || $mib > ( PackageArtifactLimit::MAXIMUM_ARTIFACT_BYTES / self::BYTES_PER_MIB ) ) {
			return null;
		}
		$bytes = (int) round( $mib * self::BYTES_PER_MIB );
		return $this->valid_integer( 'max_download_bytes', $bytes ) ? $bytes : null;
	}

	private function saved_integer( string $key, int $minimum, int $maximum ): ?int {
		$value = $this->saved_value( $key );
		return is_int( $value ) && $value >= $minimum && $value <= $maximum ? $value : null;
	}

	private function saved_value( string $key, bool $fresh = false ): mixed {
		$state = $this->read_option( $fresh );
		return is_array( $state['value'] ) && array_key_exists( $key, $state['value'] ) ? $state['value'][ $key ] : null;
	}

	/**
	 * @param array<string,mixed> $document
	 * @return array<string,array{value:bool|int,source:'default'|'saved'|'code',locked:bool,error:?string}>
	 */
	private function project( array $document, bool $include_advisories = false ): array {
		$fields = array(
			'hide_github'                  => $this->boolean_projection( $document, 'hide_github', 'RAN_BOOSTER_HIDE_GITHUB_UI' ),
			'self_update_discovery'        => $this->self_update_projection( $document ),
			'history_rows'                 => $this->integer_projection( $document, 'history_rows', 'RAN_BOOSTER_HISTORY_ROWS', 200, 100000 ),
			'history_days'                 => $this->integer_projection( $document, 'history_days', 'RAN_BOOSTER_HISTORY_DAYS', 1, 365 ),
			'max_download_bytes'           => $this->integer_projection( $document, 'max_download_bytes', 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES, PackageArtifactLimit::MAXIMUM_ARTIFACT_BYTES ),
			'branch_sources'               => $this->source_override_projection( $document, 'branch_sources' ),
			'mutable_release_auto_updates' => $this->address_bound_override_projection( $document, 'mutable_release_auto_updates', 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES' ),
			'deployment_failure_emails'    => $this->boolean_projection( $document, 'deployment_failure_emails', 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ),
		);
		if ( $include_advisories ) {
			$fields['security_advisories'] = $this->security_advisories_projection( $document );
		}

		return $fields;
	}

	/**
	 * Fail closed when RAN_BOOSTER_ADVISORIES is defined to a non-boolean value.
	 *
	 * @param array<string,mixed> $document
	 * @return array{value:bool,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private function security_advisories_projection( array $document ): array {
		if ( defined( 'RAN_BOOSTER_ADVISORIES' ) ) {
			$value = constant( 'RAN_BOOSTER_ADVISORIES' );
			return array(
				'value'  => true === $value,
				'source' => 'code',
				'locked' => true,
				'error'  => is_bool( $value ) ? null : 'invalid_code',
			);
		}

		return $this->boolean_projection( $document, 'security_advisories' );
	}

	/**
	 * A development site forces it on and locked, as PackageSourceGate allows the override
	 * there first; the saved value is kept, unread, for when the site stops being one. Then
	 * its own constant (RAN_BOOSTER_ALLOW_ and the key in upper case) wins. A saved "on" holds only
	 * for the site address it was turned on for, so a database copied to another site arrives
	 * with it off ('address_changed').
	 *
	 * @param array<string,mixed> $document
	 * @param 'branch_sources' $key
	 * @return array{value:bool,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private function source_override_projection( array $document, string $key ): array {
		if ( \RAN\Deployment\PackageSourceGate::is_development_site() ) {
			return array(
				'value'  => true,
				'source' => 'default',
				'locked' => true,
				'error'  => null,
			);
		}
		return $this->address_bound_override_projection( $document, $key, 'RAN_BOOSTER_ALLOW_' . strtoupper( $key ) );
	}

	/**
	 * Projects an address-bound opt-in override (Off by default on every environment, including development).
	 *
	 * @param array<string,mixed> $document
	 * @return array{value:bool,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private function address_bound_override_projection( array $document, string $preference_name, string $constant ): array {
		if ( defined( $constant ) ) {
			$value = constant( $constant );
			return array(
				'value'  => true === $value,
				'source' => 'code',
				'locked' => true,
				'error'  => is_bool( $value ) ? null : 'invalid_code',
			);
		}
		$field   = $this->boolean_projection( $document, $preference_name );
		$address = $document[ $preference_name . '_address' ] ?? null;
		$saved   = is_string( $address ) ? self::strip_www_prefix( $address ) : '';
		if ( true === $field['value'] && ( '' === $saved || ! hash_equals( $saved, self::site_address() ) ) ) {
			return array(
				'value'  => false,
				'source' => 'saved',
				'locked' => false,
				'error'  => 'address_changed',
			);
		}
		return $field;
	}

	/** The home address without its scheme, leading www. or trailing slash, so HTTPS and www moves keep the setting. */
	public static function site_address(): string {
		if ( ! self::has_function( 'home_url' ) || ! self::has_function( 'wp_parse_url' ) ) {
			return '';
		}
		$parts = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_string( $parts['host'] ?? null ) || '' === $parts['host'] ) {
			return '';
		}
		$host = self::strip_www_prefix( strtolower( $parts['host'] ) );
		return $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	}

	private static function strip_www_prefix( string $address ): string {
		if ( ! str_starts_with( $address, 'www.' ) ) {
			return $address;
		}
		$rest = substr( $address, 4 );
		$host = substr( $rest, 0, strcspn( $rest, ':/' ) );
		return '' !== $host && str_contains( $host, '.' ) ? $rest : $address;
	}

	/**
	 * Projects a boolean preference, letting a defined constant override and lock the saved value.
	 *
	 * @param array<string,mixed> $document
	 * @return array{value:bool,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private function boolean_projection( array $document, string $key, ?string $constant = null ): array {
		if ( null !== $constant && defined( $constant ) ) {
			$value = constant( $constant );
			return array(
				'value'  => is_bool( $value ) ? $value : $this->boolean_default( $key ),
				'source' => 'code',
				'locked' => true,
				'error'  => is_bool( $value ) ? null : 'invalid_code',
			);
		}
		if ( is_bool( $document[ $key ] ?? null ) ) {
			return array(
				'value'  => $document[ $key ],
				'source' => 'saved',
				'locked' => false,
				'error'  => null,
			);
		}
		return array(
			'value'  => $this->boolean_default( $key ),
			'source' => 'default',
			'locked' => false,
			'error'  => array_key_exists( $key, $document ) ? 'invalid_saved' : null,
		);
	}

	/**
	 * @param array<string,mixed> $document
	 * @return array{value:bool,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private function self_update_projection( array $document ): array {
		if ( defined( 'RAN_BOOSTER_SELF_UPDATE_MODE' ) ) {
			$value = constant( 'RAN_BOOSTER_SELF_UPDATE_MODE' );
			$mode  = is_string( $value ) ? strtolower( trim( $value ) ) : 'invalid';
			return array(
				'value'  => in_array( $mode, array( 'auto', 'enabled' ), true ),
				'source' => 'code',
				'locked' => true,
				'error'  => in_array( $mode, array( 'auto', 'enabled', 'disabled' ), true ) ? null : 'invalid_code',
			);
		}
		return $this->boolean_projection( $document, 'self_update_discovery' );
	}

	/**
	 * @param array<string,mixed> $document
	 * @return array{value:int,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private function integer_projection( array $document, string $key, string $constant, int $minimum, int $maximum ): array {
		if ( defined( $constant ) ) {
			$value = constant( $constant );
			$valid = is_int( $value ) && $value >= $minimum && $value <= $maximum;
			return array(
				'value'  => $valid ? $value : $this->integer_default( $key ),
				'source' => 'code',
				'locked' => true,
				'error'  => $valid ? null : 'invalid_code',
			);
		}
		$value = $document[ $key ] ?? null;
		if ( is_int( $value ) && $value >= $minimum && $value <= $maximum ) {
			return array(
				'value'  => $value,
				'source' => 'saved',
				'locked' => false,
				'error'  => null,
			);
		}
		return array(
			'value'  => $this->integer_default( $key ),
			'source' => 'default',
			'locked' => false,
			'error'  => array_key_exists( $key, $document ) ? 'invalid_saved' : null,
		);
	}

	private function valid_integer( string $key, int $value ): bool {
		return match ( $key ) {
			'history_rows' => $value >= 200 && $value <= 100000,
			'history_days' => $value >= 1 && $value <= 365,
			'max_download_bytes' => $value >= PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES && $value <= PackageArtifactLimit::MAXIMUM_ARTIFACT_BYTES,
			default => false,
		};
	}

	private function integer_default( string $key ): int {
		return match ( $key ) {
			'history_rows' => 2000,
			'history_days' => 30,
			'max_download_bytes' => self::DEFAULTS['max_download_bytes'],
			default => throw new \LogicException( 'Unknown integer preference.' ),
		};
	}

	private function boolean_default( string $key ): bool {
		return match ( $key ) {
			'hide_github' => false,
			'self_update_discovery' => true,
			'branch_sources' => false,
			'mutable_release_auto_updates' => false,
			'deployment_failure_emails' => true,
			'security_advisories' => true,
			default => throw new \LogicException( 'Unknown boolean preference.' ),
		};
	}

	/** @return array{exists:bool,value:mixed,token:string} */
	private function read_option( bool $fresh = false ): array {
		if ( $fresh ) {
			global $wpdb;
			$state = $this->read_locked_option( $wpdb, false );
			if ( null === $state ) {
				throw new \RuntimeException( 'General preferences could not be read fresh.' );
			}

			return $state;
		}
		$missing = new \stdClass();
		$value   = self::has_function( 'get_option' ) ? get_option( self::OPTION_NAME, $missing ) : $missing;
		$exists  = $value !== $missing;
		return array(
			'exists' => $exists,
			'value'  => $exists ? $value : null,
			'token'  => hash( 'sha256', $exists ? $this->serialized( $value ) : "\0missing" ),
		);
	}

	/** @return array{exists:bool,value:mixed,token:string}|null */
	private function read_locked_option( mixed $wpdb, bool $lock = true ): ?array {
		if ( ! is_object( $wpdb ) ) {
			return null;
		}
		$table = $this->option_table( $wpdb );
		if ( null === $table || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The closed optional lock suffix is selected only from this private boolean.
		$query = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s' . ( $lock ? ' FOR UPDATE' : '' ), $table, self::OPTION_NAME );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact prepared option read locks the caller-owned mutation transaction or bypasses alloptions for a fresh admission read.
		$raw = $wpdb->get_var( $query );
		if ( '' !== trim( (string) ( $wpdb->last_error ?? '' ) ) ) {
			return null;
		}
		if ( null === $raw ) {
			return array(
				'exists' => false,
				'value'  => null,
				'token'  => hash( 'sha256', "\0missing" ),
			);
		}
		$value = self::safe_unserialize( $raw );
		return array(
			'exists' => true,
			'value'  => $value,
			'token'  => hash( 'sha256', (string) $raw ),
		);
	}

	/**
	 * @param array{exists:bool,value:mixed,token:string} $expected
	 * @param array<string,mixed> $replacement
	 */
	private function write_locked_option( mixed $wpdb, array $expected, array $replacement ): bool {
		if ( ! is_object( $wpdb ) ) {
			return false;
		}
		$table = $this->option_table( $wpdb );
		if ( null === $table || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) ) {
			return false;
		}
		if ( ! $expected['exists'] ) {
			$query = $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $table, self::OPTION_NAME, $this->serialized( $replacement ) );
		} else {
			$query = $wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = \'off\' WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)', $table, $this->serialized( $replacement ), self::OPTION_NAME, $this->serialized( $expected['value'] ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact prepared compare-and-set under the held option row lock.
		$result = $wpdb->query( $query );
		return 1 === $result && '' === trim( (string) ( $wpdb->last_error ?? '' ) );
	}

	private function begin_transaction( mixed $wpdb ): bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Closed transaction statements establish the required option-gap serialization boundary.
		return is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && false !== $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) && false !== $wpdb->query( 'START TRANSACTION' );
	}

	/** @return 'saved'|'unchanged'|'stale'|'invalid'|'failed' */
	private function finish( mixed $wpdb, bool $commit, string $result ): string {
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			$result = 'failed';
		} elseif ( false === $wpdb->query( $commit ? 'COMMIT' : 'ROLLBACK' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Closed transaction completion selected from a boolean, never request input.
			if ( $commit ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Closed rollback statement clears the connection after a failed commit.
				$wpdb->query( 'ROLLBACK' );
			}
			$result = 'failed';
		}
		$this->clear_cache();
		return $this->outcome( $result );
	}

	/** @return 'saved'|'unchanged'|'stale'|'invalid'|'failed' */
	private function outcome( string $result ): string {
		return match ( $result ) {
			'saved', 'unchanged', 'stale', 'invalid', 'failed' => $result,
			default => 'failed',
		};
	}

	private function option_table( mixed $wpdb ): ?string {
		if ( ! is_object( $wpdb ) ) {
			return null;
		}
		$table = get_object_vars( $wpdb )['options'] ?? null;
		return is_string( $table ) && '' !== $table ? $table : null;
	}

	/**
	 * Decode serialized WordPress option or user-meta bytes with class instantiation disabled.
	 *
	 * @internal Shared by GeneralPreferenceStore and NoticePreference.
	 */
	public static function safe_unserialize( mixed $raw ): mixed {
		if ( ! is_string( $raw ) ) {
			return $raw;
		}
		$trimmed = trim( $raw );
		$encoded = self::has_function( 'is_serialized' ) ? is_serialized( $trimmed ) : self::looks_serialized( $trimmed );
		if ( ! $encoded ) {
			return $raw;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Suppress native unserialize notices on malformed stored bytes just as maybe_unserialize() does.
		set_error_handler( static fn (): bool => true, E_NOTICE | E_WARNING );
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decode stored scalar/array option or user-meta bytes with class instantiation disabled.
			return unserialize( $trimmed, array( 'allowed_classes' => false ) );
		} finally {
			restore_error_handler();
		}
	}

	private static function looks_serialized( string $value ): bool {
		if ( 'N;' === $value ) {
			return true;
		}
		if ( strlen( $value ) < 4 || ':' !== $value[1] ) {
			return false;
		}
		$last = substr( $value, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}

		return 1 === preg_match( '/\A(?:[aOC]:\d+:|s:\d+:"|b:[01];|i:-?\d+;|d:)/', $value );
	}

	private function serialized( mixed $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Fallback only when the WordPress option encoder is unavailable.
		return self::has_function( 'maybe_serialize' ) ? maybe_serialize( $value ) : serialize( $value );
	}

	private static function has_function( string $name ): bool {
		return function_exists( __NAMESPACE__ . '\\' . $name ) || function_exists( $name );
	}

	private function clear_cache(): void {
		if ( self::has_function( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION_NAME, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
