<?php
/**
 * Administrator boundary for Transporter Blueprint export, preview, and stateless review-bound apply flows.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use RAN\Admin\Component\AdminNotice;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\LocalSecretStoreUnavailable;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\Runtime\RuntimeSupport;
use RAN\Secrets\CredentialAuthority;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\UpdaterSupport\V1\PackageDirectory;
use Throwable;

/**
 * Narrow administrator boundary for live portability export and review.
 *
 * @phpstan-import-type PackageProviderChoice from ProviderSettingsPresenter
 */
final readonly class PortabilityController {

	public const EXPORT_ACTION        = 'ran_booster_export_blueprint';
	public const PREVIEW_ACTION       = 'ran_booster_preview_blueprint';
	public const APPLY_ACTION         = 'ran_booster_apply_blueprint';
	public const EXPORT_NONCE_ACTION  = 'ran-booster-export-blueprint';
	public const PREVIEW_NONCE_ACTION = 'ran-booster-preview-blueprint';
	public const APPLY_NONCE_ACTION   = 'ran-booster-apply-blueprint';

	/** Allowed inline HTML for linked Transporter warnings. */
	private const ALLOWED_INLINE_LINK_HTML = array(
		'a' => array(
			'href' => true,
		),
	);

	public function __construct(
		private ManagedPackageBlueprintExporter $exporter,
		private BlueprintArchive $archive,
		private PortabilityApplicationService $application,
		private ProviderSettingsPresenter $provider_settings,
		private ?ProviderTabLinks $links = null,
		private ?\RAN\Activity\ActivityStore $activity = null
	) {
	}

	public function handle_export(): mixed {
		RuntimeSupport::assert_managed_operations_allowed();

		$refusal = $this->request_refusal( self::EXPORT_NONCE_ACTION );
		if ( null !== $refusal ) {
			return $this->export_failure( $refusal, 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- isAllowed validates this purpose-specific nonce before reading input.
		try {
			$credentials = $this->selected_credentials();
		} catch ( InvalidArgumentException $failure ) {
			return $this->export_failure( __( 'The selected packages or repository credentials changed or are invalid. Reload this page and try again.', 'ran-booster' ), 400, 'selection', $failure );
		}
		// Exporting secret material needs the secret authority that changing it does; nothing on this site changes.
		if ( array() !== $credentials && ! CredentialAuthority::held() ) {
			return $this->export_failure( __( 'You do not have permission to export repository credentials.', 'ran-booster' ), 403, 'authority' );
		}
		if ( array() !== $credentials && ! BlueprintArchive::sealing_available() ) {
			BoosterLogger::log(
				'Blueprint archive refused.',
				array(
					'operation'    => 'portability_archive',
					'outcome_code' => 'sealing_unavailable',
				)
			);
			return $this->export_failure( self::archive_refusal_message( 'sealing_unavailable' ), 503 );
		}
		$password       = $this->password_from_request( 'password' );
		$confirmation   = $this->password_from_request( 'password_confirmation' );
		$password_error = self::export_password_error( array() !== $credentials, $password, $confirmation );

		if ( null !== $password_error ) {
			return $this->export_failure(
				$password_error['message'],
				400,
				'password',
				null,
				$password_error['code'],
				$password_error['field']
			);
		}

		try {
			$report    = array();
			$blueprint = $this->exporter->export( $credentials, $this->selected_packages(), $report );
		} catch ( LocalSecretStoreUnavailable $failure ) {
			/* translators: 1: opening link tag to Secure credential storage in Settings, or nothing; 2: closing link tag, or nothing. */
			$template = __( '%1$sEncrypted credential storage%2$s is unavailable, so Booster did not export credentials.', 'ran-booster' );
			return $this->export_failure(
				sprintf( $template, '', '' ),
				409,
				'export',
				$failure,
				link_template: $template,
				link_url: current_user_can( 'manage_options' ) ? $this->storage_settings_url() : null
			);
		} catch ( InvalidCredentialInput $failure ) {
			$provider_code = 1 === count( $credentials ) ? (string) array_key_first( $credentials ) : '';
			$link          = '' !== $provider_code && ( null === $this->links || $this->links->available( $provider_code ) )
				? ProviderTabLinks::credential_link( $this->links, $provider_code )
				: null;
			/* translators: 1: opening link tag to the provider's Credentials tab, or nothing; 2: closing link tag, or nothing. */
			$template = __( 'A selected repository credential needs to be reviewed and re-saved in %1$sCredentials settings%2$s before it can be exported.', 'ran-booster' );
			return $this->export_failure(
				sprintf( $template, '', '' ),
				409,
				'export',
				$failure,
				link_template: $template,
				link_url: $link['url'] ?? null
			);
		} catch ( PackageStorageFailure $failure ) {
			return $this->export_failure( $failure->getMessage(), $failure->is_database_unsupported() ? 503 : 500, 'export', $failure );

		} catch ( InvalidArgumentException $failure ) {
			return $this->export_failure( __( 'The selected packages or repository credentials changed or are invalid. Reload this page and try again.', 'ran-booster' ), 400, 'export', $failure );
		} catch ( Throwable $failure ) {
			return $this->export_failure( __( 'Booster could not read the managed package selection. Try again.', 'ran-booster' ), 500, 'export', $failure );
		}

		$step = 'temp_dir';
		try {
			$bytes = $this->staged_export_bytes( $blueprint, $password, $step );
			nocache_headers();
			header( 'Content-Type: application/zip' );
			header( 'X-RAN-Blueprint-Requirement-Warnings: ' . (string) count( $report ) );
			header( 'Content-Disposition: attachment; filename="' . $this->export_filename( home_url(), time() ) . '"' );
			header( 'Content-Length: ' . (string) strlen( $bytes ) );
			echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Emits only the fully read, bounded ZIP after validation.
		} catch ( Throwable $failure ) {
			$message = 'archive_read' === $step ? __( 'Booster could not read the Blueprint ZIP. Try again.', 'ran-booster' ) : __( 'Booster could not create the Blueprint ZIP. Try again.', 'ran-booster' );
			return $this->export_failure( $message, 500, $step, 'temp_dir' === $step ? null : $failure );
		}

		$this->record_export( $blueprint );
		exit;
	}

	/**
	 * The ZIP is sent: ran_booster_activity_recorded listeners run after the row and log line, outside the
	 * recording's catch, and whatever they print or flush until the request ends is discarded so nothing follows
	 * the download.
	 */
	private function record_export( PackageBlueprint $blueprint ): void {
		\RAN\Activity\ActivityStore::discard_output();
		\RAN\Activity\ActivityStore::announce_after(
			function () use ( $blueprint ): void {
				$this->record_export_activity( $blueprint );
			}
		);
		// The request ends here, so an export inside other Booster work announces that work's outcomes too.
		\RAN\Activity\ActivityStore::announce_held();
	}

	/** After delivery only: one site-level Activity row and one codes-only log line, each with the export's counts. */
	private function record_export_activity( PackageBlueprint $blueprint ): void {
		$names = array(
			'exported_plugins'     => array(),
			'exported_themes'      => array(),
			'exported_credentials' => array_map( static fn ( $credential ): string => $credential->label, $blueprint->credentials ),
		);
		foreach ( $blueprint->packages as $package ) {
			$names[ 'exported_' . $package->type . 's' ][] = $package->display_name;
		}
		$counts = array(
			'plugin_count'     => count( $names['exported_plugins'] ),
			'theme_count'      => count( $names['exported_themes'] ),
			'credential_count' => count( $names['exported_credentials'] ),
		);
		// The ZIP is already sent: a recording failure, or a database error page it prints, must not reach the download.
		$level     = ob_get_level();
		$buffering = ob_start();
		try {
			$this->activity?->complete(
				$this->activity->begin(
					'',
					new \RAN\Activity\ActivityRequest( 'blueprint.export' ),
					array(
						'subject_type'     => 'site',
						'subject_identity' => 'site',
						'adoption_token'   => null,
						'context'          => '',
						'purpose'          => null,
						'provenance'       => 'core',
						'actor'            => get_current_user_id(),
					)
				),
				'succeeded',
				'blueprint.exported',
				facts: $counts + array_filter( array_map( self::export_names( ... ), $names ), static fn ( string $value ): bool => '' !== $value )
			);
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Blueprint export Activity not recorded.',
				$failure,
				array(
					'operation' => 'portability_export',
					'step'      => 'activity',
				)
			);
		} finally {
			// Close only the buffer opened here; the outer buffers may still hold the ZIP bytes.
			while ( $buffering && ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
		BoosterLogger::log(
			'Blueprint export finished.',
			array(
				'operation'    => 'portability_export',
				'outcome_code' => 'exported',
			) + $counts
		);
	}

	/**
	 * Names for the Activity details only, in export order, joined by \x1F until the list would encode past 1300
	 * bytes. A name the Activity store would refuse as a secret or a token is skipped; skipped and unlisted names
	 * read as "and N more".
	 *
	 * @param list<string> $names
	 */
	private static function export_names( array $names ): string {
		$kept = '';
		foreach ( $names as $name ) {
			if ( 1 === preg_match( \RAN\Activity\ActivityStore::SECRET_SHAPE, $name ) || 1 === preg_match( \RAN\Activity\ActivityStore::TOKEN_SHAPE, $name ) ) {
				continue;
			}
			$next = '' === $kept ? $name : $kept . "\x1F" . $name;
			if ( strlen( (string) wp_json_encode( $next ) ) > 1300 ) {
				break;
			}
			$kept = $next;
		}
		return $kept;
	}

	private function export_filename( string $site_url, int $timestamp ): string {
		$parts = wp_parse_url( $site_url );
		$host  = is_array( $parts ) && is_string( $parts['host'] ?? null ) ? $parts['host'] : '';
		// Parse the original host before IDNA: parse_url may replace UTF-8 bytes in some locales.
		if ( is_array( $parts ) && preg_match( '~\Ahttps?://([^/?#@:]+)(?::[0-9]+)?(?:[/?#]|\z)~i', $site_url, $matches ) ) {
			$host = $matches[1];
		} elseif ( is_array( $parts ) && ( isset( $parts['user'] ) || isset( $parts['pass'] ) || preg_match( '/[^\x00-\x7f]/', $host ) ) ) {
			$host = '';
		}
		$ip      = trim( $host, '[]' );
		$encoded = false;
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$host    = 'ipv6-' . str_replace( ':', '-', $ip );
			$encoded = true;
		} elseif ( preg_match( '/[^\x00-\x7f]/', $host ) ) {
			try {
				if ( ! preg_match( '//u', $host ) || preg_match( '/[^a-z0-9.\-\x80-\xff]/i', $host ) ) {
					$host = '';
				} elseif ( function_exists( 'idn_to_ascii' ) && defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) && defined( 'INTL_IDNA_VARIANT_UTS46' ) ) {
					$host = (string) idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
				} else {
					$host    = 'utf8-' . bin2hex( $host );
					$encoded = true;
				}
			} catch ( Throwable ) {
				$host = '';
			}
		} elseif ( preg_match( '/[^a-z0-9.-]/i', $host ) ) {
			$host = '';
		}
		$host  = strtolower( $host );
		$host  = str_ends_with( $host, '.' ) ? substr( $host, 0, -1 ) : $host;
		$valid = $encoded
			? preg_match( '/^(?:utf8-(?:[0-9a-f]{2})+|ipv6-[a-f0-9.-]{2,})$/D', $host )
			: preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host );
		$host  = str_replace( '.', '', $host );
		if ( strlen( $host ) > 213 || ! $valid ) {
			$host = 'site';
		}

		return gmdate( 'Ymd-His', $timestamp ) . '_' . $host . '_ran_booster_blueprint.zip';
	}

	private function staged_export_bytes( #[\SensitiveParameter] PackageBlueprint $blueprint, #[\SensitiveParameter] ?string $password, string &$step, ?bool $windows_platform = null ): string {
		$is_windows          = $windows_platform ?? ( 'Windows' === PHP_OS_FAMILY || '\\' === DIRECTORY_SEPARATOR );
		$enforce_posix_modes = ! $is_windows || array() !== $blueprint->credentials;
		$euid                = $enforce_posix_modes && function_exists( 'posix_geteuid' ) ? posix_geteuid() : null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Keep filesystem warnings, including open_basedir restrictions, inside the export boundary.
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			clearstatcache( true );
			$allowed_roots = self::open_basedir_roots();
			$configured    = self::configured_temp_root();
			$root          = '' === $configured ? false : realpath( $configured );
			if ( ! is_string( $root ) || ! is_dir( $root ) || ! self::within_open_basedir( $root, $allowed_roots ) ) {
				throw new InvalidArgumentException();
			}
			// Validate custody on the canonical root and each accessible ancestor up to the open_basedir or filesystem boundary.
			$ancestor_uids = array();
			for ( $ancestor = $root; ; ) {
				$stat = lstat( $ancestor );
				if ( ! is_array( $stat )
					|| 0040000 !== ( $stat['mode'] & 0170000 )
					|| ( $enforce_posix_modes && 0 !== ( $stat['mode'] & 0022 ) && 0 === ( $stat['mode'] & 01000 ) )
					|| ( $enforce_posix_modes && null !== $euid && 0 !== $stat['uid'] && $euid !== $stat['uid'] ) ) {
					throw new InvalidArgumentException();
				}
				if ( ! $enforce_posix_modes ) {
					break;
				}
				$ancestor_uids[] = $stat['uid'];
				$parent          = dirname( $ancestor );
				if ( $parent === $ancestor || ! self::within_open_basedir( $parent, $allowed_roots ) ) {
					break;
				}
				$ancestor = $parent;
			}
			$directory = self::trim_trailing_separators( $root ) . DIRECTORY_SEPARATOR . 'ran-booster-blueprint-' . bin2hex( random_bytes( 16 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Atomic private creation must succeed under the canonical root, with no fallback.
			if ( ! mkdir( $directory, 0700 ) ) {
				throw new InvalidArgumentException();
			}
			$dir_stat = lstat( $directory );
			if ( ! is_array( $dir_stat )
				|| 0040000 !== ( $dir_stat['mode'] & 0170000 )
				|| 0 === $dir_stat['ino']
				|| ( $enforce_posix_modes && 0700 !== ( $dir_stat['mode'] & 0777 ) )
				|| ( $enforce_posix_modes && null !== $euid && $euid !== $dir_stat['uid'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an unverified directory that failed mode, identity, or owner checks.
				rmdir( $directory );
				throw new InvalidArgumentException();
			}
			if ( $enforce_posix_modes && null === $euid ) {
				foreach ( $ancestor_uids as $ancestor_uid ) {
					if ( 0 !== $ancestor_uid && $dir_stat['uid'] !== $ancestor_uid ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the empty staging directory when an ancestor fails kernel-derived owner checks.
						rmdir( $directory );
						throw new InvalidArgumentException();
					}
				}
			}
		} finally {
			restore_error_handler();
		}
		$path    = $directory . DIRECTORY_SEPARATOR . BlueprintArchive::FILENAME;
		$pending = true;
		$cleanup = static function () use ( $directory, $path, $dir_stat, $enforce_posix_modes, &$pending ): array {
			if ( ! $pending ) {
				return array(
					'cleaned' => true,
					'private' => true,
				);
			}
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contains staging cleanup warnings inside the export boundary.
			set_error_handler( static fn (): bool => true, E_WARNING );
			try {
				$state = self::directory_identity_state( $directory, $dir_stat, $enforce_posix_modes );
				if ( 'mismatch' === $state ) {
					return array(
						'cleaned' => false,
						'private' => false,
					);
				}
				$private = 'private' === $state;
				clearstatcache( true, $path );
				if ( ( is_file( $path ) || is_link( $path ) ) && ! unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only the archive inside this request's verified private directory.
					return array(
						'cleaned' => false,
						'private' => $private,
					);
				}
				if ( ! rmdir( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this request's verified directory after the archive.
					return array(
						'cleaned' => false,
						'private' => $private,
					);
				}
				$pending = false;
				return array(
					'cleaned' => true,
					'private' => $private,
				);
			} finally {
				restore_error_handler();
			}
		};
		register_shutdown_function(
			static function () use ( $cleanup ): void {
				$cleanup();
			}
		);
		try {
			$step = 'archive_write';
			$this->archive->write_to( $path, $blueprint, array() === $blueprint->credentials ? null : $password );
			if ( 'private' !== self::directory_identity_state( $directory, $dir_stat, $enforce_posix_modes ) ) {
				throw new InvalidArgumentException();
			}
			$step  = 'archive_read';
			$bytes = $this->archive_bytes( $path );
			if ( 'private' !== self::directory_identity_state( $directory, $dir_stat, $enforce_posix_modes ) ) {
				throw new InvalidArgumentException();
			}
		} catch ( Throwable $exception ) {
			if ( ! $cleanup()['cleaned'] ) {
				$step = 'archive_cleanup';
			}
			throw $exception;
		}
		$step   = 'archive_cleanup';
		$result = $cleanup();
		if ( ! $result['cleaned'] || ! $result['private'] ) {
			throw new InvalidArgumentException();
		}

		return $bytes;
	}

	/** @return list<string> */
	private static function open_basedir_roots(): array {
		$raw = ini_get( 'open_basedir' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$roots = array();
		foreach ( explode( PATH_SEPARATOR, $raw ) as $entry ) {
			if ( '' === $entry ) {
				continue;
			}
			$resolved = realpath( $entry );
			$path     = is_string( $resolved ) ? $resolved : $entry;
			$trimmed  = self::trim_trailing_separators( $path );
			$roots[]  = '' === $trimmed ? DIRECTORY_SEPARATOR : $trimmed;
		}

		return $roots;
	}

	/** @param list<string> $allowed_roots */
	private static function within_open_basedir( string $path, array $allowed_roots ): bool {
		if ( array() === $allowed_roots ) {
			return true;
		}
		$trimmed    = self::trim_trailing_separators( $path );
		$normalized = '' === $trimmed ? DIRECTORY_SEPARATOR : $trimmed;
		foreach ( $allowed_roots as $allowed ) {
			if ( DIRECTORY_SEPARATOR === $allowed
				|| $normalized === $allowed
				|| str_starts_with( $normalized, $allowed . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}

		return false;
	}

	private static function configured_temp_root(): string {
		if ( defined( 'WP_TEMP_DIR' ) ) {
			$configured = constant( 'WP_TEMP_DIR' );
			return is_string( $configured ) ? $configured : '';
		}
		$configured = get_temp_dir();
		if ( '/' === DIRECTORY_SEPARATOR ) {
			$candidates = array();
			if ( function_exists( 'sys_get_temp_dir' ) ) {
				$candidates[] = sys_get_temp_dir();
			}
			$candidates[] = ini_get( 'upload_tmp_dir' );
			foreach ( $candidates as $candidate ) {
				if ( ! is_string( $candidate ) || '' === $candidate ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Matches get_temp_dir() fallback when wp_is_writable() is unavailable.
				$writable = function_exists( 'wp_is_writable' ) ? wp_is_writable( $candidate ) : is_writable( $candidate );
				if ( ! is_dir( $candidate ) || ! $writable ) {
					continue;
				}
				$posix_candidate = rtrim( $candidate, '/' );
				if ( str_ends_with( $posix_candidate, '\\' )
					&& rtrim( $posix_candidate, '/\\' ) . '/' === $configured ) {
					return $posix_candidate;
				}
				// WordPress stopped at this higher-priority writable candidate; do not fall through to a lower-priority sibling.
				break;
			}
		}

		return $configured;
	}

	private static function trim_trailing_separators( string $path ): string {
		$separators = ( '\\' === DIRECTORY_SEPARATOR ) ? '/\\' : '/';

		return rtrim( $path, $separators );
	}

	/**
	 * @phpstan-impure
	 * @param array{dev: int, ino: int, uid: int, mode: int} $expected
	 * @return 'private'|'widened'|'mismatch'
	 */
	private static function directory_identity_state( string $directory, array $expected, bool $enforce_posix_modes = true ): string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contains missing-directory lstat warnings inside the export boundary.
		set_error_handler( static fn (): bool => true, E_WARNING );
		try {
			clearstatcache( true, $directory );
			$current = lstat( $directory );
		} finally {
			restore_error_handler();
		}
		if ( ! is_array( $current )
			|| 0040000 !== ( $current['mode'] & 0170000 )
			|| 0 === $expected['ino']
			|| 0 === $current['ino']
			|| $current['dev'] !== $expected['dev']
			|| $current['ino'] !== $expected['ino']
			|| $current['uid'] !== $expected['uid'] ) {
			return 'mismatch';
		}
		if ( ! $enforce_posix_modes ) {
			return 'private';
		}

		return 0700 === ( $current['mode'] & 0777 ) ? 'private' : 'widened';
	}

	private static function archive_refusal_message( ?string $code ): string {
		return match ( $code ) {
			'sealing_unavailable' => __( 'Enable the PHP Sodium extension to use Blueprints that include credentials.', 'ran-booster' ),
			'legacy_format' => __( 'This Blueprint uses an older format and must be exported again.', 'ran-booster' ),
			default => __( 'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.', 'ran-booster' ),
		};
	}

	private function archive_bytes( string $path ): string {
		$size = is_file( $path ) ? filesize( $path ) : false;
		if ( ! is_int( $size ) || $size < 1 || $size > BlueprintArchive::MAX_BYTES ) {
			throw new InvalidArgumentException();
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contains private temporary-file warnings inside the fixed administrator error boundary.
		set_error_handler( static fn(): bool => true );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only this request's bounded private temporary ZIP before headers are sent.
			$bytes = file_get_contents( $path );
		} finally {
			restore_error_handler();
		}
		if ( ! is_string( $bytes ) || strlen( $bytes ) !== $size ) {
			throw new InvalidArgumentException();
		}

		return $bytes;
	}

	/**
	 * Handle stateless full-page HTML Blueprint preview and apply submissions for no-JS clients.
	 *
	 * @return array<string, mixed> View locals for the Transporter screen, or an empty array on non-matching requests.
	 */
	public function handle_native_request(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Exact action dispatch only; preview and apply validate purpose-specific nonces before reading uploads or mutating state.
		$action = $_POST['action'] ?? null;
		if ( ! AdminHttpTransport::is_post_request() || wp_doing_ajax() || AdminHttpTransport::is_htmx_request()
			|| ! is_string( $action ) || ! in_array( $action, array( self::PREVIEW_ACTION, self::APPLY_ACTION ), true ) ) {
			return array();
		}

		RuntimeSupport::assert_managed_operations_allowed();

		if ( self::PREVIEW_ACTION === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Exact field selection only; evaluate_preview validates PREVIEW_NONCE_ACTION before reading uploads or input.
			$preview = $this->evaluate_preview( true, isset( $_POST['preview_nonce'] ) ? 'preview_nonce' : 'nonce' );
			return isset( $preview['error'] )
				? array( 'portability_native_preview_error' => $preview['error'] )
				: array(
					'portability_native_review_html'     => $preview['built']['html'],
					'portability_native_review_rows'     => $preview['built']['rows'],
					'portability_native_review_lookups'  => $preview['built']['lookups'],
					'portability_native_preview_message' => __( 'Blueprint reviewed.', 'ran-booster' ),
				);
		}

		return \RAN\Activity\ActivityStore::announce_after( fn (): array => $this->native_apply_result() );
	}

	/** @return array<string, mixed> */
	private function native_apply_result(): array {
		$refusal = $this->request_refusal( self::APPLY_NONCE_ACTION );
		if ( null !== $refusal ) {
			return array( 'portability_native_apply_error' => $refusal );
		}
		$upload = $this->uploaded_blueprint();
		if ( null === $upload ) {
			return array( 'portability_native_apply_error' => __( 'Choose the same Blueprint ZIP to apply the selected changes.', 'ran-booster' ) );
		}

		try {
			$blueprint = $this->archive->read_from( $upload['tmp_name'], $this->password_from_request( 'password' ), $refusal_code );
			try {
				$selected           = array_values( array_unique( $this->selected_rows() ?? array() ) );
				$decisions          = $this->credential_decisions( $blueprint, true );
				$target_credentials = $this->target_credential_ids();
				$lookup_decisions   = $this->lookup_decisions( $blueprint );
			} catch ( InvalidArgumentException ) {
				return array( 'portability_native_apply_error' => __( 'The selected package or credential choices are invalid. Review the Blueprint again.', 'ran-booster' ) );
			}
			$pending_lookups = array_filter( $lookup_decisions, static fn ( array $d ): bool => BlueprintCredentialAction::LEAVE !== $d['action'] );
			if ( array() === $selected && array() === $pending_lookups ) {
				return array( 'portability_native_apply_error' => __( 'Select at least one change to apply.', 'ran-booster' ) );
			}

			$row_actions               = $this->post_array( 'row_actions' );
			$row_review_nonces         = $this->post_array( 'row_review_nonces' );
			$row_release_reviews       = $this->post_array( 'row_release_reviews' );
			$row_release_review_nonces = $this->post_array( 'row_release_review_nonces' );
			$unreviewed                = array();
			$unreviewed_message        = __( 'The reviewed selection changed or expired. No changes were applied. Update the review before applying.', 'ran-booster' );
			foreach ( $selected as $row ) {
				$package    = $blueprint->packages[ $row ] ?? null;
				$row_action = $this->normalize_row_action( $row_actions[ $row ] ?? null );
				if ( $package instanceof BlueprintPackage
					&& false !== $this->verified_row_review( $blueprint, $row, $package, $row_action, 'adopt' === $row_action, $decisions, $target_credentials[ $row ] ?? null, $row_release_reviews[ $row ] ?? null, $row_release_review_nonces[ $row ] ?? null, $row_review_nonces[ $row ] ?? null ) ) {
					continue;
				}
				$this->log_apply_result( $package, 'skipped', 'none' );
				$unreviewed[] = array(
					'label'   => $this->native_row_label( $package, $row ),
					'status'  => 'skipped',
					'message' => $unreviewed_message,
				);
			}
			foreach ( $pending_lookups as $ordinal => $decision ) {
				$credential = $blueprint->credentials[ $ordinal ] ?? null;
				if ( $credential instanceof BlueprintCredential
					&& $this->verify_review_nonce_value( $decision['review_nonce'], $this->lookup_review_nonce_action( $blueprint, $ordinal, $credential, $decision['action'], $decision['target_id'], $decision['expected'] ) ) ) {
					continue;
				}
				$this->log_lookup_result( 'skipped', null, $credential instanceof BlueprintCredential ? $credential->provider : null );
				/* translators: %s: Blueprint credential label. */
				$label        = sprintf( __( 'Public repository lookup “%s”', 'ran-booster' ), $credential->label ?? (string) $ordinal );
				$unreviewed[] = array(
					'label'   => $label,
					'status'  => 'skipped',
					'message' => $unreviewed_message,
				);
			}
			if ( array() !== $unreviewed ) {
				return array( 'portability_native_apply_results' => $unreviewed );
			}

			$results = array();
			foreach ( PortabilityApplicationService::apply_order( $blueprint, $selected ) as $row ) {
				$package    = $blueprint->packages[ $row ] ?? null;
				$row_action = $this->normalize_row_action( $row_actions[ $row ] ?? null );
				try {
					$outcome = $this->apply_package_row( $blueprint, $row, $row_action, 'adopt' === $row_action, $decisions, $target_credentials, $selected, $row_release_reviews[ $row ] ?? null, $row_release_review_nonces[ $row ] ?? null, $row_review_nonces[ $row ] ?? null );
				} catch ( Throwable $failure ) {
					$outcome = array( 'result' => $this->apply_failure( $failure ) );
				}
				$results[] = $this->native_outcome_entry( $this->native_row_label( $package, $row ), $outcome );
			}
			foreach ( $pending_lookups as $ordinal => $decision ) {
				$credential = $blueprint->credentials[ $ordinal ] ?? null;
				/* translators: %s: Blueprint credential label. */
				$label     = sprintf( __( 'Public repository lookup “%s”', 'ran-booster' ), $credential->label ?? (string) $ordinal );
				$results[] = $this->native_outcome_entry( $label, $this->apply_lookup_decision( $blueprint, $ordinal, $decision['action'], $decision['target_id'], $decision['expected'] ) );
			}

			return array( 'portability_native_apply_results' => $results );
		} catch ( PackageStorageFailure $failure ) {
			return array( 'portability_native_apply_error' => $failure->getMessage() );
		} catch ( Throwable ) {
			return array( 'portability_native_apply_error' => self::archive_refusal_message( $refusal_code ?? null ) );
		}
	}

	/**
	 * Render one canonical Blueprint apply result notice shared by no-JS and HTMX apply flows.
	 */
	public static function apply_result_notice_markup(
		string $status,
		string $label,
		string $message,
		string $credential_state = '',
		bool $include_live_role = true
	): string {
		$intent = match ( true ) {
			in_array( $status, array( 'installed', 'adopted', 'credential_available', 'lookup_set', 'lookup_replaced', 'unchanged', 'succeeded', 'updated' ), true ) => 'success',
			in_array( $status, array( 'skipped', 'changed', 'unconfirmed' ), true ) => 'warning',
			'pending' === $status => 'info',
			default => 'error',
		};
		$text            = '' !== $message ? $message : __( 'Package result unavailable.', 'ran-booster' );
		$summary         = '' !== $label ? $label . ' — ' . $text : $text;
		$credential_note = match ( $credential_state ) {
			'transferred_available' => __( 'Transferred credential is available on this site.', 'ran-booster' ),
			'target_selected'       => __( 'Selected saved credential was verified for this repository.', 'ran-booster' ),
			'unavailable'           => __( 'Repository credential was not made available on this site.', 'ran-booster' ),
			default                 => '',
		};
		$summary_html = esc_html( $summary );
		if ( in_array( $intent, array( 'error', 'warning' ), true ) && current_user_can( 'manage_options' ) && 1 === preg_match( '/\b([a-f0-9]{32})\b\.?\z/', $message, $activity_match ) ) {
			$activity_url = AdminRoutes::activity_id_url( $activity_match[1] );
			if ( null !== $activity_url ) {
				$summary_html .= ' <a href="' . esc_url( $activity_url ) . '">' . esc_html__( 'View in Activity', 'ran-booster' ) . '</a>';
			}
		}
		$body       = '<p>' . $summary_html . '</p>'
			. ( '' !== $credential_note ? '<p>' . esc_html( $credential_note ) . '</p>' : '' );
		$attributes = array(
			'data-portability-apply-status' => $status,
		);
		if ( $include_live_role ) {
			$attributes['role'] = 'error' === $intent ? 'alert' : 'status';
		}

		return AdminNotice::markup(
			$intent,
			$body,
			array(
				'classes'    => array( 'ran-booster-portability__apply-result' ),
				'attributes' => $attributes,
			)
		);
	}

	private function native_row_label( ?BlueprintPackage $package, int $row ): string {
		return $package instanceof BlueprintPackage
			? $package->display_name . ' (' . $package->identifier . ')'
			: sprintf( /* translators: %d: 1-based row number. */ __( 'Row %d', 'ran-booster' ), $row + 1 );
	}

	/** @return array<int|string, mixed> */
	private function post_array( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only after APPLY_NONCE_ACTION validation.
		return is_array( $_POST[ $key ] ?? null ) ? $_POST[ $key ] : array();
	}

	/**
	 * @param array{error:string,http_status:int}|array{result:array<string, mixed>} $outcome
	 * @return array{label:string,status:string,message:string,credential_state:string}
	 */
	private function native_outcome_entry( string $label, array $outcome ): array {
		return array(
			'label'            => $label,
			'status'           => isset( $outcome['error'] ) ? 'failed' : ( is_string( $outcome['result']['status'] ?? null ) ? $outcome['result']['status'] : 'failed' ),
			'message'          => isset( $outcome['error'] ) ? $outcome['error'] : ( is_string( $outcome['result']['message'] ?? null ) ? $outcome['result']['message'] : '' ),
			'credential_state' => ! isset( $outcome['error'] ) && is_string( $outcome['result']['credential_state'] ?? null ) ? $outcome['result']['credential_state'] : '',
		);
	}

	/** @return array{error:string,http_status:int,error_code?:string,error_field?:string} */
	private function error_outcome( string $message, int $http_status, ?string $error_code = null, ?string $error_field = null ): array {
		$outcome = array(
			'error'       => $message,
			'http_status' => $http_status,
		);
		if ( null !== $error_code ) {
			$outcome['error_code'] = $error_code;
		}
		if ( null !== $error_field ) {
			$outcome['error_field'] = $error_field;
		}

		return $outcome;
	}

	public function handle_preview(): mixed {
		RuntimeSupport::assert_managed_operations_allowed();

		$preview = $this->evaluate_preview( false );
		if ( isset( $preview['error'] ) ) {
			if ( AdminHttpTransport::is_htmx_request() ) {
				return $this->preview_htmx_error(
					$preview['error'],
					$preview['http_status'],
					$preview['error_code'] ?? null,
					$preview['error_field'] ?? null
				);
			}
			$payload = array( 'message' => $preview['error'] );
			if ( isset( $preview['error_code'] ) ) {
				$payload['code'] = $preview['error_code'];
			}
			if ( isset( $preview['error_field'] ) ) {
				$payload['field'] = $preview['error_field'];
			}
			return wp_send_json_error( $payload, $preview['http_status'] );
		}

		return $this->preview_success( $preview['built']['html'] );
	}

	/** Emit an HTMX error notice fragment carrying any closed field/code routing attributes. */
	private function preview_htmx_error( string $message, int $status, ?string $error_code = null, ?string $error_field = null ): never {
		$attributes = array(
			'data-portability-preview-notice' => true,
		);
		if ( null !== $error_code ) {
			$attributes['data-portability-error-code'] = $error_code;
		}
		if ( null !== $error_field ) {
			$attributes['data-portability-error-field'] = $error_field;
		}
		AdminHttpTransport::send_htmx_ajax_html(
			$status,
			AdminNotice::markup(
				'error',
				'<p data-portability-preview-message>' . esc_html( $message ) . '</p>',
				array(
					'id'         => 'ran-booster-portability-import-preview-message',
					'attributes' => $attributes,
				)
			),
			array(
				'HX-Retarget' => '#ran-booster-portability-import-preview-message',
				'HX-Reswap'   => 'outerHTML',
				'HX-Reselect' => 'unset',
			)
		);
	}

	/**
	 * Validate, read, and render a Blueprint preview shared by AJAX, HTMX, and native HTML flows.
	 *
	 * @return array{error:string,http_status:int,error_code?:string,error_field?:string}|array{built:array{html:string,rows:list<array<string, mixed>>,lookups:array<int, string>}}
	 */
	private function evaluate_preview( bool $native_form, string $nonce_field = 'nonce' ): array {
		$refusal = $this->request_refusal( self::PREVIEW_NONCE_ACTION, $nonce_field );
		if ( null !== $refusal ) {
			return $this->error_outcome( $refusal, 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- request_refusal validates this purpose-specific nonce before reading the native upload.
		$upload = $this->uploaded_blueprint();
		if ( null === $upload ) {
			return $this->error_outcome( __( 'Choose a valid Blueprint ZIP.', 'ran-booster' ), 400, 'blueprint_missing', 'blueprint' );
		}

		try {
			$blueprint      = $this->archive->read_from( $upload['tmp_name'], $this->password_from_request( 'password' ), $refusal_code );
			$preserve_state = $native_form || AdminHttpTransport::is_htmx_request();
			try {
				$decisions        = $this->credential_decisions( $blueprint, $native_form );
				$targets          = $this->target_credential_ids();
				$lookup_decisions = $preserve_state ? $this->lookup_decisions( $blueprint ) : array();
				$selected_rows    = $preserve_state ? $this->submitted_selected_rows() : null;
				$offered_rows     = $preserve_state ? $this->submitted_offered_rows() : null;
			} catch ( InvalidArgumentException ) {
				return $this->error_outcome( __( 'The repository credential decisions are invalid. Review the Blueprint again.', 'ran-booster' ), 400 );
			}
			$refusal = $this->credential_refusal( $decisions, $targets, false, $lookup_decisions );
			if ( null !== $refusal ) {
				$this->log_credential_refusal( $refusal );
				return $this->error_outcome( __( 'You cannot use or import repository credentials on this site. Choose another credential decision.', 'ran-booster' ), 403 );
			}
			$next_start    = $this->requested_index( 'review_start', PackageBlueprint::MAX_PACKAGES ) ?? 0;
			$current_start = $this->requested_index( 'review_current_start', PackageBlueprint::MAX_PACKAGES );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only after PREVIEW_NONCE_ACTION validation.
			$previous_digest = is_string( $_POST['review_credentials_digest'] ?? null ) ? wp_unslash( $_POST['review_credentials_digest'] ) : null;
			$current_digest  = $this->credential_selection_digest( $decisions, $targets );
			$review_start    = $preserve_state && null !== $current_start && is_string( $previous_digest ) && ! hash_equals( $current_digest, $previous_digest )
				? $current_start
				: $next_start;
			$built           = $this->build_review_data( $blueprint, $decisions, $targets, $lookup_decisions, $selected_rows, $review_start, $offered_rows );
			return array(
				'built' => $native_form
					? $built
					: array(
						'html'    => $built['html'],
						'rows'    => array(),
						'lookups' => array(),
					),
			);
		} catch ( PackageStorageFailure $failure ) {
			return $this->error_outcome( $failure->getMessage(), $failure->is_database_unsupported() ? 503 : 500 );
		} catch ( Throwable ) {
			return $this->error_outcome( self::archive_refusal_message( $refusal_code ?? null ), 400 );
		}
	}

	public function handle_apply(): mixed {
		RuntimeSupport::assert_managed_operations_allowed();
		// The JSON response ends the request, so it is sent only after ran_booster_activity_recorded listeners have
		// run, outside the per-package and request failure conversion below.
		$respond = \RAN\Activity\ActivityStore::announce_after( fn (): \Closure => $this->apply_response() );

		return $respond();
	}

	/**
	 * Emit an apply outcome as a PHP-rendered notice fragment for HTMX requests or JSON for legacy AJAX callers.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function send_apply_outcome( array $payload, int $http_status = 200, string $label = '', bool $is_error = false ): mixed {
		if ( ! AdminHttpTransport::is_htmx_request() ) {
			return $is_error
				? wp_send_json_error( $payload, $http_status )
				: wp_send_json_success( $payload );
		}
		$status           = $is_error ? 'failed' : ( is_string( $payload['status'] ?? null ) ? $payload['status'] : 'failed' );
		$message          = is_string( $payload['message'] ?? null ) ? $payload['message'] : '';
		$credential_state = ! $is_error && is_string( $payload['credential_state'] ?? null ) ? $payload['credential_state'] : '';

		AdminHttpTransport::send_htmx_ajax_html(
			$is_error ? $http_status : 200,
			self::apply_result_notice_markup( $status, $label, $message, $credential_state, false )
		);
	}

	/** @return \Closure(): mixed The response to send once the apply's outcomes are announced. */
	private function apply_response(): \Closure {
		$refusal = $this->request_refusal( self::APPLY_NONCE_ACTION );
		if ( null !== $refusal ) {
			return fn (): mixed => $this->send_apply_outcome( array( 'message' => $refusal ), 403, '', true );
		}

		$upload = $this->uploaded_blueprint();
		$lookup = $this->requested_index( 'lookup', PackageBlueprint::MAX_CREDENTIALS );
		if ( null !== $upload && null !== $lookup ) {
			return $this->lookup_response( $upload['tmp_name'], $lookup );
		}
		$row = $this->requested_index( 'row', PackageBlueprint::MAX_PACKAGES );
		if ( null === $upload || null === $row ) {
			return fn (): mixed => $this->send_apply_outcome( array( 'message' => __( 'Choose the same Blueprint and package row to apply.', 'ran-booster' ) ), 400, '', true );
		}

		$row_label = '';
		try {
			$blueprint = $this->archive->read_from( $upload['tmp_name'], $this->password_from_request( 'password' ), $refusal_code );
			$row_label = $this->native_row_label( $blueprint->packages[ $row ] ?? null, $row );
			try {
				$decisions          = $this->credential_decisions( $blueprint );
				$target_credentials = $this->target_credential_ids();
			} catch ( InvalidArgumentException ) {
				return fn (): mixed => $this->send_apply_outcome( array( 'message' => __( 'The repository credential decisions are invalid. Review the Blueprint again.', 'ran-booster' ) ), 400, $row_label, true );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- apply_response validated APPLY_NONCE_ACTION above.
			$outcome = $this->apply_package_row( $blueprint, $row, $this->requested_action(), '1' === (string) ( $_POST['adopt'] ?? '' ), $decisions, $target_credentials, $this->selected_rows(), $_POST['release_review'] ?? null, $_POST['release_review_nonce'] ?? null, $_POST['review_nonce'] ?? null );
			return isset( $outcome['error'] )
				? fn (): mixed => $this->send_apply_outcome( array( 'message' => $outcome['error'] ), $outcome['http_status'], $row_label, true )
				: fn (): mixed => $this->send_apply_outcome( $outcome['result'], 200, $row_label );
		} catch ( PackageStorageFailure $failure ) {
			BoosterLogger::log_exception(
				'portability package apply failed',
				$failure,
				array(
					'operation' => 'portability_apply',
					'step'      => 'apply',
				)
			);
			return fn (): mixed => $this->send_apply_outcome( array( 'message' => $failure->getMessage() ), $failure->is_database_unsupported() ? 503 : 500, $row_label, true );
		} catch ( Throwable $failure ) {
			if ( isset( $refusal_code ) ) {
				return fn (): mixed => $this->send_apply_outcome(
					array(
						'status'  => 'failed',
						'message' => self::archive_refusal_message( $refusal_code ),
					),
					200,
					$row_label
				);
			}
			$failed = $this->apply_failure( $failure );
			return fn (): mixed => $this->send_apply_outcome( $failed, 200, $row_label );
		}
	}

	/**
	 * Validate review nonces, enforce credential authority, and apply one reviewed package row.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $decisions
	 * @param array<int, string>                                                    $target_credentials
	 * @param list<int>|null                                                        $selected_rows
	 * @return array{error:string,http_status:int}|array{result:array<string, mixed>}
	 */
	private function apply_package_row( PackageBlueprint $blueprint, int $row, ?string $row_action, bool $adopt, array $decisions, array $target_credentials, ?array $selected_rows, mixed $raw_release_review, mixed $raw_release_review_nonce, mixed $raw_review_nonce ): array {
		$package = $blueprint->packages[ $row ] ?? null;
		$ordinal = $package instanceof BlueprintPackage ? $this->credential_ordinal_for_package( $blueprint, $package ) : null;
		if ( null !== $ordinal && isset( $target_credentials[ $row ] ) ) {
			return $this->error_outcome( __( 'The repository credential decisions are invalid. Review the Blueprint again.', 'ran-booster' ), 400 );
		}
		// Each Apply submits every row's choices but uses only this row's credential.
		$refusal = $this->credential_refusal(
			null === $ordinal ? array() : array_intersect_key( $decisions, array( $ordinal => true ) ),
			array_intersect_key( $target_credentials, array( $row => true ) ),
			null !== $ordinal && BlueprintCredentialAction::IMPORT === ( $decisions[ $ordinal ]['action'] ?? null )
		);
		if ( null !== $refusal ) {
			$this->log_credential_refusal( $refusal );
			return $this->error_outcome( __( 'You cannot use or import repository credentials on this site. Choose another credential decision.', 'ran-booster' ), 403 );
		}
		$release_review = null;
		if ( $package instanceof BlueprintPackage ) {
			$verified = $this->verified_row_review( $blueprint, $row, $package, $row_action, $adopt, $decisions, $target_credentials[ $row ] ?? null, $raw_release_review, $raw_release_review_nonce, $raw_review_nonce );
			if ( false === $verified ) {
				$message = null !== $package->release_configuration && 'install' === $row_action
					? null
					: __( 'The reviewed selection changed or expired. Review the Blueprint again.', 'ran-booster' );
				return array( 'result' => $this->review_again( $package, $message ) );
			}
			$release_review = $verified;
		}
		$can_install = $package instanceof BlueprintPackage && current_user_can( 'plugin' === $package->type ? 'install_plugins' : 'install_themes' );
		$can_adopt   = $package instanceof BlueprintPackage && $this->can_adopt_package_type( $package->type );
		$result      = $this->application->apply( $blueprint, $row, $row_action, $decisions, $target_credentials[ $row ] ?? null, $adopt, $can_install, $selected_rows, $release_review, $can_adopt );
		$this->log_apply_result( $package, $result['status'], $result['credential_state'] );

		return array( 'result' => $result );
	}

	/**
	 * Verify the stateless review nonce for one package row, returning parsed release evidence when required.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $decisions
	 * @return array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null|false
	 */
	private function verified_row_review( PackageBlueprint $blueprint, int $row, BlueprintPackage $package, ?string $row_action, bool $adopt, array $decisions, ?string $target_credential_id, mixed $raw_release_review, mixed $raw_release_review_nonce, mixed $raw_review_nonce ): array|null|false {
		if ( null !== $package->release_configuration && 'install' === $row_action ) {
			try {
				$release_review = $this->parse_release_review( $raw_release_review );
			} catch ( InvalidArgumentException ) {
				return false;
			}
			return null !== $release_review && $this->valid_release_review_nonce( $blueprint, $row, $release_review, $target_credential_id, $decisions, $raw_release_review_nonce )
				? $release_review
				: false;
		}

		// Every other row is bound to its review the same stateless way (PT-019): nothing is stored between them.
		return $this->verify_review_nonce_value( $raw_review_nonce, $this->row_review_nonce_action( $blueprint, $row, $row_action, $adopt, $target_credential_id, $decisions ) )
			? null
			: false;
	}

	/** One reviewed lookup decision, apart from any package row: one codes-only log line and no Activity row. */
	private function lookup_response( string $path, int $ordinal ): \Closure {
		$lookup_label = __( 'Public repository lookup', 'ran-booster' );
		try {
			$blueprint = $this->archive->read_from( $path, $this->password_from_request( 'password' ), $refusal_code );
		} catch ( Throwable ) {
			$result = array(
				'status'  => 'failed',
				'message' => isset( $refusal_code ) ? self::archive_refusal_message( $refusal_code ) : __( 'Public repository lookup was not changed. Review the Blueprint again.', 'ran-booster' ),
			);
			$this->log_lookup_result( $result['status'] );
			return fn (): mixed => $this->send_apply_outcome( $result, 200, $lookup_label );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_apply validates its purpose-specific nonce first.
		$action = is_string( $_POST['lookup_action'] ?? null ) ? BlueprintCredentialAction::tryFrom( wp_unslash( $_POST['lookup_action'] ) ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_apply validates its purpose-specific nonce first.
		$target = is_string( $_POST['lookup_target_id'] ?? null ) ? wp_unslash( $_POST['lookup_target_id'] ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_apply validates its purpose-specific nonce first.
		$expected = is_string( $_POST['lookup_expected'] ?? null ) ? wp_unslash( $_POST['lookup_expected'] ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_apply validates its purpose-specific nonce first.
		$review_nonce = $_POST['lookup_review_nonce'] ?? null;

		$credential = $blueprint->credentials[ $ordinal ] ?? null;
		if ( $credential instanceof BlueprintCredential ) {
			/* translators: %s: Blueprint credential label. */
			$lookup_label = sprintf( __( 'Public repository lookup “%s”', 'ran-booster' ), '' !== $credential->label ? $credential->label : $this->provider_label( $credential->provider ) );
		}
		if ( ! $credential instanceof BlueprintCredential
			|| ! $credential->public_lookup
			|| ! is_string( $expected )
			|| ! $this->verify_review_nonce_value( $review_nonce, $this->ajax_lookup_review_nonce_action( $blueprint, $ordinal, $credential, $expected ) ) ) {
			$this->log_lookup_result( 'skipped', null, $credential instanceof BlueprintCredential ? $credential->provider : null );
			return fn (): mixed => $this->send_apply_outcome(
				array(
					'status'           => 'skipped',
					'message'          => __( 'The reviewed selection changed or expired. Review the Blueprint again.', 'ran-booster' ),
					'credential_state' => 'none',
				),
				200,
				$lookup_label
			);
		}

		$outcome = $this->apply_lookup_decision( $blueprint, $ordinal, $action, $target, $expected );
		return isset( $outcome['error'] )
			? fn (): mixed => $this->send_apply_outcome( array( 'message' => $outcome['error'] ), $outcome['http_status'], $lookup_label, true )
			: fn (): mixed => $this->send_apply_outcome( $outcome['result'], 200, $lookup_label );
	}

	/**
	 * Validate authority and apply one reviewed public-lookup credential decision.
	 *
	 * @return array{error:string,http_status:int}|array{result:array<string, mixed>}
	 */
	private function apply_lookup_decision( PackageBlueprint $blueprint, int $ordinal, ?BlueprintCredentialAction $action, ?string $target, ?string $expected ): array {
		$credential = $blueprint->credentials[ $ordinal ] ?? null;
		if ( null === $action || null === $credential || ! $credential->public_lookup || ! is_string( $expected )
			|| ( '' !== $expected && 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', $expected ) )
			|| ( BlueprintCredentialAction::TARGET === $action ) !== is_string( $target ) ) {
			return $this->error_outcome( __( 'The repository credential decisions are invalid. Review the Blueprint again.', 'ran-booster' ), 400 );
		}
		$refusal = $this->credential_refusal(
			array(
				$ordinal => array(
					'action'    => $action,
					'target_id' => $target,
				),
			),
			array(),
			BlueprintCredentialAction::IMPORT === $action
		);
		if ( null !== $refusal ) {
			$this->log_credential_refusal( $refusal );
			return $this->error_outcome( __( 'You cannot use or import repository credentials on this site. Choose another credential decision.', 'ran-booster' ), 403 );
		}

		try {
			$result = $this->application->apply_public_lookup( $blueprint, $ordinal, $action, $target, $expected );
		} catch ( Throwable $failure ) {
			$result = $failure instanceof LocalSecretStoreUnavailable
				? array(
					'status'           => 'failed',
					'category'         => LocalSecretStoreUnavailable::CATEGORY,
					'message'          => __( 'Target credential storage is unavailable. Configure secure storage, then review the Blueprint again.', 'ran-booster' ),
					'credential_state' => 'unavailable',
				)
				: array(
					'status'  => 'failed',
					'message' => __( 'Public repository lookup was not changed. Review the Blueprint again.', 'ran-booster' ),
				);
		}
		$this->log_lookup_result( $result['status'], is_string( $result['category'] ?? null ) ? $result['category'] : null, $credential->provider );

		return array( 'result' => $result );
	}

	private function log_lookup_result( string $status, ?string $state = null, ?string $provider = null ): void {
		BoosterLogger::log(
			'Blueprint lookup credential apply finished.',
			array_filter(
				array(
					'operation'    => 'portability_apply',
					'step'         => 'public_lookup',
					'outcome_code' => $status,
					'state'        => $state,
					'provider'     => $provider,
				)
			)
		);
	}

	/**
	 * Build the display-safe review HTML and row metadata from one parsed Blueprint.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}>                                                         $credential_decisions
	 * @param array<int, string>                                                                                                            $target_credential_ids
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string,expected:string,has_expected?:bool,review_nonce?:?string}> $lookup_decisions
	 * @param list<int>|null                                                                                                                $selected_rows
	 * @param list<int>|null                                                                                                                $offered_rows
	 * @return array{html: string, rows: list<array<string, mixed>>, lookups: array<int, string>}
	 */
	private function build_review_data( PackageBlueprint $blueprint, array $credential_decisions, array $target_credential_ids, array $lookup_decisions = array(), ?array $selected_rows = null, int $review_start = 0, ?array $offered_rows = null ): array {
		$package_count      = count( $blueprint->packages );
		$current_start      = $package_count > 0 && $review_start > 0 && $review_start < $package_count ? $review_start : 0;
		$next_review_start  = null;
		$items              = $this->application->review( $blueprint, $credential_decisions, $target_credential_ids, $current_start, $next_review_start );
		$apply_ranks        = array_flip( PortabilityApplicationService::apply_order( $blueprint ) );
		$rows               = array();
		$provider_list      = null;
		$local_report       = $this->application->local_report( $blueprint );
		$credentials_digest = $this->credential_selection_digest( $credential_decisions, $target_credential_ids );

		foreach ( $items as $index => $item ) {
			$credential_ordinal         = $this->credential_ordinal_for_package( $blueprint, $item->package );
			$row                        = $this->row(
				$item,
				$credential_ordinal,
				$target_credential_ids[ $index ] ?? null,
				null !== $credential_ordinal
					&& BlueprintCredentialAction::IMPORT === ( $credential_decisions[ $credential_ordinal ]['action'] ?? null )
					&& TargetPackageAction::MANAGED === $item->action,
				$provider_list
			);
			$row['apply_order']         = $apply_ranks[ $index ] ?? $index;
			$row['comparison']          = $this->application->compare_local( $item->package );
			$row['requirements']        = $local_report['requirements']['packages'][ $index ];
			$row['repository_conflict'] = isset( $local_report['repository_conflicts'][ $index ] );
			if ( isset( $row['release_review'] ) ) {
				$row['release_review_nonce'] = wp_create_nonce( $this->release_review_nonce_action( $blueprint, $index, $row['release_review'], $target_credential_ids[ $index ] ?? null, $credential_decisions ) );
			} else {
				$row['review_nonce'] = wp_create_nonce( $this->row_review_nonce_action( $blueprint, $index, $item->action->value, TargetPackageAction::ADOPT === $item->action, $target_credential_ids[ $index ] ?? null, $credential_decisions ) );
			}
			$rows[] = $row;
		}

		$credentials = array() === $blueprint->credentials
			? array()
			: $this->credential_rows( $blueprint, $credential_decisions, $items, $provider_list, $lookup_decisions );
		$lookups     = array();
		foreach ( $credentials as $credential ) {
			if ( 'lookup' === ( $credential['role'] ?? null )
				&& ! empty( $credential['decision_required'] )
				&& ( empty( $credential['import_unavailable'] ) || ! empty( $credential['target_choices'] ) )
				&& is_int( $credential['ordinal'] ?? null ) ) {
				$lookups[ $credential['ordinal'] ] = is_string( $credential['current_id'] ?? null ) ? $credential['current_id'] : '';
			}
		}

		return array(
			'html'    => $this->render_review(
				$rows,
				$credentials,
				$local_report['requirements']['summary'],
				$this->provider_trust_notices( $blueprint ),
				$selected_rows,
				$next_review_start,
				$current_start,
				$credentials_digest,
				$offered_rows
			),
			'rows'    => $rows,
			'lookups' => $lookups,
		);
	}

	/**
	 * Non-secret digest of reviewed credential choices so no-JS Update review repeats the current window when choices change.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $decisions
	 * @param array<int, string>                                                    $targets
	 */
	private function credential_selection_digest( array $decisions, array $targets ): string {
		$normalized = array();
		foreach ( $decisions as $ordinal => $decision ) {
			$normalized[ $ordinal ] = array( $decision['action']->value, $decision['target_id'] );
		}
		ksort( $normalized, SORT_NUMERIC );
		ksort( $targets, SORT_NUMERIC );

		return hash( 'sha256', (string) wp_json_encode( array( $normalized, $targets ) ) );
	}

	/** @return list<int>|null */
	private function submitted_selected_rows(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from evaluate_preview after PREVIEW_NONCE_ACTION validation.
		$submitted = '1' === ( $_POST['selected_rows_submitted'] ?? null );
		$selected  = $this->selected_rows();
		if ( null !== $selected ) {
			return array_values( array_unique( $selected ) );
		}

		return $submitted ? array() : null;
	}

	/** @return list<int>|null */
	private function submitted_offered_rows(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from evaluate_preview after PREVIEW_NONCE_ACTION validation.
		$raw = $_POST['selected_rows_offered'] ?? null;
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		if ( ! is_string( $raw ) ) {
			throw new InvalidArgumentException();
		}
		$parts = explode( ',', wp_unslash( $raw ) );
		if ( count( $parts ) > PackageBlueprint::MAX_PACKAGES ) {
			throw new InvalidArgumentException();
		}
		$offered = array();
		foreach ( $parts as $part ) {
			if ( 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,2})\z/D', $part ) || (int) $part >= PackageBlueprint::MAX_PACKAGES ) {
				throw new InvalidArgumentException();
			}
			$offered[] = (int) $part;
		}

		return array_values( array_unique( $offered ) );
	}

	/** @return list<int>|null */
	private function selected_rows(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_apply validates the purpose-specific nonce before reading the selection.
		$rows = $_POST['selected_rows'] ?? null;
		if ( null === $rows ) {
			return null;
		}
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || array() === $rows || count( $rows ) > PackageBlueprint::MAX_PACKAGES ) {
			throw new InvalidArgumentException();
		}
		$result = array();
		foreach ( $rows as $row ) {
			if ( ! is_string( $row ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,2})\z/D', $row ) || (int) $row >= PackageBlueprint::MAX_PACKAGES ) {
				throw new InvalidArgumentException();
			}
			$result[] = (int) $row;
		}
		return $result;
	}

	/** @return array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null */
	private function parse_release_review( mixed $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || strlen( $value ) > 4096 ) {
			throw new InvalidArgumentException();
		}
		$review = json_decode( wp_unslash( $value ), true );
		if ( ! is_array( $review ) || array_keys( $review ) !== array( 'release_id', 'tag', 'version', 'channel', 'fingerprint', 'package_root', 'main_file' ) ) {
			throw new InvalidArgumentException();
		}
		$release_id   = $review['release_id'];
		$tag          = $review['tag'];
		$version      = $review['version'];
		$channel      = $review['channel'];
		$fingerprint  = $review['fingerprint'];
		$package_root = $review['package_root'];
		$main_file    = $review['main_file'];
		foreach ( array( $release_id, $tag, $version, $channel, $fingerprint, $package_root, $main_file ) as $field ) {
			if ( ! is_string( $field ) || '' === $field || strlen( $field ) > 255 ) {
				throw new InvalidArgumentException();
			}
		}

		return array(
			'release_id'   => $release_id,
			'tag'          => $tag,
			'version'      => $version,
			'channel'      => $channel,
			'fingerprint'  => $fingerprint,
			'package_root' => $package_root,
			'main_file'    => $main_file,
		);
	}

	/** @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions
	 * @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string} $release_review */
	private function valid_release_review_nonce( PackageBlueprint $blueprint, int $row, array $release_review, ?string $target_credential_id, array $credential_decisions, mixed $nonce = false ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the purpose-specific review nonce; handle_apply validates its operation nonce.
		$candidate = false === $nonce ? ( $_POST['release_review_nonce'] ?? null ) : $nonce;
		return $this->verify_review_nonce_value( $candidate, $this->release_review_nonce_action( $blueprint, $row, $release_review, $target_credential_id, $credential_decisions ) );
	}

	/** Either tick of a purpose-specific review nonce, bound to the complete apply intent its action hashes. */
	private function verify_review_nonce_value( mixed $nonce, string $action ): bool {
		return AdminHttpTransport::verify_nonce( is_string( $nonce ) ? wp_unslash( $nonce ) : $nonce, $action );
	}

	/** @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions
	 * @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string} $release_review */
	private function release_review_nonce_action( PackageBlueprint $blueprint, int $row, array $release_review, ?string $target_credential_id, array $credential_decisions ): string {
		return $this->review_nonce_action( 'release-review', $blueprint, $row, array( 'release_review' => $release_review ), $target_credential_id, $credential_decisions );
	}

	/** @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions */
	private function row_review_nonce_action( PackageBlueprint $blueprint, int $row, ?string $review_action, bool $adopt, ?string $target_credential_id, array $credential_decisions ): string {
		return $this->review_nonce_action(
			'row-review',
			$blueprint,
			$row,
			array(
				'review_action' => $review_action,
				'adopt'         => $adopt,
			),
			$target_credential_id,
			$credential_decisions
		);
	}

	/**
	 * The artifact identity covers every package's provider, repository, branch, subdirectory and release policy;
	 * the server-keyed digest of canonical JSON additionally binds credential secrets between Review and Apply.
	 *
	 * @param array<string, mixed>                                                  $intent
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions
	 */
	private function review_nonce_action( string $purpose, PackageBlueprint $blueprint, int $row, array $intent, ?string $target_credential_id, array $credential_decisions ): string {
		$decisions = array();
		foreach ( $credential_decisions as $ordinal => $decision ) {
			$decisions[ $ordinal ] = array(
				'action'    => $decision['action']->value,
				'target_id' => $decision['target_id'],
			);
		}
		ksort( $decisions, SORT_NUMERIC );
		$scope = array(
			'artifact_identity' => $blueprint->artifact_identity(),
			'blueprint_binding' => hash_hmac( 'sha256', $blueprint->canonical_json(), wp_salt( 'nonce' ) ),
			'row'               => $row,
		) + $intent + array(
			'target_credential_id' => $target_credential_id,
			'credential_decisions' => $decisions,
		);

		return 'ran-booster-portability-' . $purpose . '|' . hash( 'sha256', (string) wp_json_encode( $scope ) );
	}

	/**
	 * Base stateless scope binding a public-lookup card to the reviewed Blueprint, credential, and expected setting.
	 *
	 * @return array{artifact_identity:string,blueprint_binding:string,ordinal:int,provider:string,credential_binding:string,expected:string}
	 */
	private function lookup_review_scope( PackageBlueprint $blueprint, int $ordinal, #[\SensitiveParameter] BlueprintCredential $credential, string $expected ): array {
		return array(
			'artifact_identity'  => $blueprint->artifact_identity(),
			'blueprint_binding'  => hash_hmac( 'sha256', $blueprint->canonical_json(), wp_salt( 'nonce' ) ),
			'ordinal'            => $ordinal,
			'provider'           => $credential->provider,
			'credential_binding' => hash_hmac( 'sha256', (string) wp_json_encode( $credential->to_array() ), wp_salt( 'nonce' ) ),
			'expected'           => $expected,
		);
	}

	/** Stateless review-nonce scope binding an AJAX public-lookup review card to the reviewed Blueprint, credential, and expected setting. */
	private function ajax_lookup_review_nonce_action( PackageBlueprint $blueprint, int $ordinal, #[\SensitiveParameter] BlueprintCredential $credential, string $expected ): string {
		return 'ran-booster-portability-lookup-card-review|' . hash( 'sha256', (string) wp_json_encode( $this->lookup_review_scope( $blueprint, $ordinal, $credential, $expected ) ) );
	}

	/** Stateless review-nonce scope binding a native public-lookup decision to the reviewed Blueprint, credential, expected setting, and choice. */
	private function lookup_review_nonce_action( PackageBlueprint $blueprint, int $ordinal, #[\SensitiveParameter] BlueprintCredential $credential, BlueprintCredentialAction $action, ?string $target_id, string $expected ): string {
		$scope = $this->lookup_review_scope( $blueprint, $ordinal, $credential, $expected ) + array(
			'action'    => $action->value,
			'target_id' => BlueprintCredentialAction::TARGET === $action ? $target_id : null,
		);

		return 'ran-booster-portability-lookup-review|' . hash( 'sha256', (string) wp_json_encode( $scope ) );
	}

	/** @return array{status:string,message:string,credential_state:string} */
	private function review_again( BlueprintPackage $package, ?string $message = null ): array {
		$this->log_apply_result( $package, 'skipped', 'none' );
		return array(
			'status'           => 'skipped',
			'message'          => $message ?? __( 'The reviewed release evidence changed or expired. Review the Blueprint again.', 'ran-booster' ),
			'credential_state' => 'none',
		);
	}

	private function preview_success( string $html ): mixed {
		if ( ! AdminHttpTransport::is_htmx_request() ) {
			return wp_send_json_success( array( 'html' => $html ) );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The existing review partial escapes its display-safe controller projection.
		echo $html;
		wp_die();
	}

	/**
	 * Using any credential, saved or carried, needs CredentialAuthority; importing also needs file changes allowed.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}>                                                         $decisions
	 * @param array<int, string>                                                                                                            $targets
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string,expected:string,has_expected?:bool,review_nonce?:?string}> $lookup_decisions
	 */
	private function credential_refusal( array $decisions, array $targets, bool $imports, array $lookup_decisions = array() ): ?string {
		$uses = array() !== $targets
			|| array() !== array_filter(
				array_merge( array_values( $decisions ), array_values( $lookup_decisions ) ),
				static fn ( array $decision ): bool => BlueprintCredentialAction::LEAVE !== $decision['action']
			);
		if ( ( $uses || $imports ) && ! CredentialAuthority::held() ) {
			return 'credential_authority_missing';
		}

		return $imports && PackageMutationGuard::file_mods_disabled() ? 'file_mods_disallowed' : null;
	}

	private function log_credential_refusal( string $code ): void {
		BoosterLogger::log(
			'Blueprint credential use refused.',
			array(
				'operation'    => 'portability_credentials',
				'outcome_code' => $code,
			)
		);
	}

	private function request_refusal( string $nonce_action, string $field = 'nonce' ): ?string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return __( 'You do not have permission to manage Blueprints.', 'ran-booster' );
		}
		if ( ! check_ajax_referer( $nonce_action, $field, false ) ) {
			return __( 'Your session expired. Reload the page and try again.', 'ran-booster' );
		}

		return null;
	}

	/** A step logs the failure, codes only; the session refusal, which any visitor can cause, passes none. */
	private function export_failure(
		string $message,
		int $status,
		?string $step = null,
		?Throwable $failure = null,
		?string $error_code = null,
		?string $error_field = null,
		?string $link_template = null,
		?string $link_url = null
	): mixed {
		if ( null !== $step ) {
			$context = array(
				'operation'   => 'portability_export',
				'step'        => $step,
				'http_status' => (string) $status,
			);
			if ( null === $failure ) {
				BoosterLogger::log( 'Blueprint export failed.', $context );
			} else {
				BoosterLogger::log_exception( 'Blueprint export failed.', $failure, $context );
			}
		}
		if ( $this->is_inline_export_request() ) {
			$payload = array( 'message' => $message );
			if ( null !== $link_template && null !== $link_url && '' !== trim( $link_url )
				&& 1 === preg_match( '/%1\$s(.*?)%2\$s/s', $link_template, $matches ) && '' !== $matches[1] ) {
				$payload['link'] = array(
					'url'   => $link_url,
					'label' => $matches[1],
				);
			}
			if ( null !== $error_code ) {
				$payload['code'] = $error_code;
			}
			if ( null !== $error_field ) {
				$payload['field'] = $error_field;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_send_json_error serialises the message and applies the integer HTTP status.
			return wp_send_json_error( $payload, $status );
		}

		if ( null !== $link_template && null !== $link_url && '' !== trim( $link_url ) ) {
			wp_die( wp_kses( self::linked_warning_markup( $link_template, $link_url ), self::ALLOWED_INLINE_LINK_HTML ), '', array( 'response' => (int) abs( $status ) ) );
		} else {
			wp_die( esc_html( $message ), '', array( 'response' => (int) abs( $status ) ) );
		}
	}

	/** Format a translatable `%1$s...%2$s` warning template with an escaped link for `wp_kses()` filtering. */
	private static function linked_warning_markup( string $template, string $url ): string {
		return sprintf(
			esc_html( $template ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		);
	}

	private function is_inline_export_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This only selects the response shape after handle_export has validated its nonce.
		$format = $_POST['response_format'] ?? null;

		return is_string( $format ) && 'json' === $format;
	}

	private function password_from_request( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from handlers guarded by isAllowed.
		$value = $_POST[ $key ] ?? null;

		return is_string( $value ) && '' !== $value ? wp_unslash( $value ) : null;
	}

	/**
	 * Validate the export password and confirmation when credentials are included.
	 *
	 * @return array{code:'password_required'|'password_mismatch'|'password_weak',field:'password'|'password_confirmation',message:string}|null
	 */
	private static function export_password_error( bool $include_credentials, #[\SensitiveParameter] ?string $password, #[\SensitiveParameter] ?string $confirmation ): ?array {
		if ( ! $include_credentials ) {
			return null;
		}
		if ( null === $password ) {
			return array(
				'code'    => 'password_required',
				'field'   => 'password',
				'message' => __( 'Choose a Blueprint password before exporting credentials.', 'ran-booster' ),
			);
		}
		if ( $password !== $confirmation ) {
			return array(
				'code'    => 'password_mismatch',
				'field'   => 'password_confirmation',
				'message' => __( 'The passwords do not match. Nothing was exported.', 'ran-booster' ),
			);
		}
		if ( ! BlueprintArchive::accepts_password( $password ) ) {
			return array(
				'code'    => 'password_weak',
				'field'   => 'password',
				'message' => __( 'Password is too short or too simple.', 'ran-booster' ),
			);
		}

		return null;
	}


	/** @return array{tmp_name:string}|null */
	private function uploaded_blueprint(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller validates its operation nonce first.
		$upload = $_FILES['blueprint'] ?? null;
		if ( ! is_array( $upload ) || UPLOAD_ERR_OK !== ( $upload['error'] ?? null )
			|| ! is_string( $upload['tmp_name'] ?? null ) || ! is_uploaded_file( $upload['tmp_name'] )
			|| ! is_string( $upload['name'] ?? null ) || ! str_ends_with( strtolower( $upload['name'] ), '.zip' ) ) {
			return null;
		}

		return array( 'tmp_name' => $upload['tmp_name'] );
	}

	private function requested_index( string $key, int $limit ): ?int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only after preview or apply validates its purpose-specific nonce.
		$value  = $_POST[ $key ] ?? null;
		$parsed = is_string( $value ) && ctype_digit( $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;
		if ( false === $parsed || $parsed >= $limit ) {
			return null;
		}

		return $parsed;
	}

	/** @return list<array{type:string,identifier:string}> */
	private function selected_packages(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_export validates its purpose-specific nonce first.
		$input = $_POST['packages'] ?? null;
		if ( ! is_array( $input ) || array_diff( array_keys( $input ), array( 'plugin', 'theme' ) ) ) {
			throw new InvalidArgumentException();
		}

		$selected = array();
		$seen     = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifiers = $input[ $type ] ?? array();
			if ( ! is_array( $identifiers ) || ! array_is_list( $identifiers ) ) {
				throw new InvalidArgumentException();
			}
			foreach ( $identifiers as $identifier ) {
				if ( ! is_string( $identifier ) ) {
					throw new InvalidArgumentException();
				}
				$identifier = wp_unslash( $identifier );
				$key        = $type . "\0" . $identifier;
				if ( '' === $identifier || strlen( $identifier ) > 255 || 1 !== preg_match( '//u', $identifier )
					|| preg_match( '/[\x00-\x1F\x7F]/', $identifier ) || isset( $seen[ $key ] )
					|| count( $selected ) >= PackageBlueprint::MAX_PACKAGES ) {
					throw new InvalidArgumentException();
				}
				$seen[ $key ] = true;
				$selected[]   = compact( 'type', 'identifier' );
			}
		}
		if ( array() === $selected ) {
			throw new InvalidArgumentException();
		}

		return $selected;
	}

	/** @return array<string, list<string>> */
	private function selected_credentials(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_export validates its purpose-specific nonce first.
		$input = $_POST['credentials'] ?? array();
		if ( ! is_array( $input ) ) {
			throw new InvalidArgumentException();
		}

		$selected = array();
		$count    = 0;
		foreach ( $input as $provider => $ids ) {
			if ( ! is_string( $provider ) || 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/', $provider )
				|| ! is_array( $ids ) || ! array_is_list( $ids ) || array() === $ids ) {
				throw new InvalidArgumentException();
			}
			foreach ( $ids as $id ) {
				$id = is_string( $id ) ? wp_unslash( $id ) : '';
				if ( SecretsFile::CONSTANT_PROFILE === $id || 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', $id )
					|| isset( $selected[ $provider ][ $id ] ) || ++$count > PackageBlueprint::MAX_CREDENTIALS ) {
					throw new InvalidArgumentException();
				}
				$selected[ $provider ][ $id ] = true;
			}
		}

		return array_map( 'array_keys', $selected );
	}

	private function requested_action(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_apply validates its purpose-specific nonce first.
		return $this->normalize_row_action( $_POST['review_action'] ?? null );
	}

	private function normalize_row_action( mixed $value ): ?string {
		return is_string( $value ) && in_array( $value, array( 'install', 'adopt', 'managed', 'protected', 'blocked' ), true ) ? $value : null;
	}

	/** @return array<int, string> */
	private function target_credential_ids(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from nonce-guarded Preview and Apply handlers.
		$input = $_POST['target_credentials'] ?? array();
		if ( ! is_array( $input ) || count( $input ) > PackageBlueprint::MAX_PACKAGES ) {
			throw new InvalidArgumentException();
		}

		$ids = array();
		foreach ( $input as $index => $value ) {
			$canonical = is_int( $index ) ? (string) $index : $index;
			$parsed    = ctype_digit( $canonical ) ? filter_var( $canonical, FILTER_VALIDATE_INT ) : false;
			if ( false === $parsed || $parsed >= PackageBlueprint::MAX_PACKAGES
				|| ! is_string( $value ) || SecretsFile::CONSTANT_PROFILE === wp_unslash( $value )
				|| ( '' !== $value && 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', wp_unslash( $value ) ) ) ) {
				throw new InvalidArgumentException();
			}
			if ( '' !== $value ) {
				$ids[ $parsed ] = wp_unslash( $value );
			}
		}

		return $ids;
	}

	/** @return array<int, array{action:BlueprintCredentialAction,target_id:?string}> */
	private function credential_decisions( PackageBlueprint $blueprint, bool $native_form = false ): array {
		$decisions = array();
		foreach ( $this->credential_decision_entries( $blueprint, 'credential_decisions', array( 'action', 'target_id' ) ) as $ordinal => $value ) {
			$action_value = $value['action'] ?? null;
			$target       = $value['target_id'] ?? null;
			// Native HTML forms keep the saved-credential <select> enabled without JS, so an untouched card submits only an empty target_id.
			if ( $native_form && null === $action_value && '' === $target ) {
				continue;
			}
			$action = is_string( $action_value ) ? BlueprintCredentialAction::tryFrom( wp_unslash( $action_value ) ) : null;
			if ( $native_form && null !== $action && BlueprintCredentialAction::TARGET !== $action ) {
				if ( null !== $target && ! is_string( $target ) ) {
					throw new InvalidArgumentException();
				}
				$target = null;
			}
			if ( null === $action || ( BlueprintCredentialAction::TARGET === $action
					? ! is_string( $target ) || SecretsFile::CONSTANT_PROFILE === wp_unslash( $target ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', wp_unslash( $target ) )
					: null !== $target ) ) {
				throw new InvalidArgumentException();
			}
			$decisions[ $ordinal ] = array(
				'action'    => $action,
				'target_id' => BlueprintCredentialAction::TARGET === $action ? wp_unslash( $target ) : null,
			);
		}

		return $decisions;
	}

	/** @return array<int, array{action:BlueprintCredentialAction,target_id:?string,expected:string,has_expected:bool,review_nonce:?string}> */
	private function lookup_decisions( PackageBlueprint $blueprint ): array {
		$decisions = array();
		foreach ( $this->credential_decision_entries( $blueprint, 'lookup_decisions', array( 'action', 'target_id', 'expected', 'review_nonce' ) ) as $ordinal => $value ) {
			$action       = is_string( $value['action'] ?? null ) ? BlueprintCredentialAction::tryFrom( wp_unslash( $value['action'] ) ) : null;
			$target       = $value['target_id'] ?? null;
			$has_expected = array_key_exists( 'expected', $value );
			$expected     = $value['expected'] ?? '';
			$review_nonce = $value['review_nonce'] ?? null;
			if ( ! $blueprint->credentials[ $ordinal ]->public_lookup || null === $action || ! is_string( $expected )
				|| ( null !== $review_nonce && ! is_string( $review_nonce ) )
				|| ( '' !== $expected && 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', wp_unslash( $expected ) ) )
				|| ( BlueprintCredentialAction::TARGET === $action
					? ! is_string( $target ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', wp_unslash( $target ) )
					: null !== $target && ! is_string( $target ) ) ) {
				throw new InvalidArgumentException();
			}
			$decisions[ $ordinal ] = array(
				'action'       => $action,
				'target_id'    => BlueprintCredentialAction::TARGET === $action && is_string( $target ) ? wp_unslash( $target ) : null,
				'expected'     => wp_unslash( $expected ),
				'has_expected' => $has_expected,
				'review_nonce' => is_string( $review_nonce ) ? wp_unslash( $review_nonce ) : null,
			);
		}

		return $decisions;
	}

	/**
	 * @param list<string> $allowed_keys
	 * @return array<int, array<string, mixed>>
	 */
	private function credential_decision_entries( PackageBlueprint $blueprint, string $key, array $allowed_keys ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from nonce-guarded Preview and Apply handlers.
		$input = $_POST[ $key ] ?? array();
		if ( ! is_array( $input ) || count( $input ) > PackageBlueprint::MAX_CREDENTIALS ) {
			throw new InvalidArgumentException();
		}

		$entries = array();
		foreach ( $input as $ordinal => $value ) {
			$canonical = is_int( $ordinal ) ? (string) $ordinal : $ordinal;
			$parsed    = ctype_digit( $canonical ) ? filter_var( $canonical, FILTER_VALIDATE_INT ) : false;
			if ( false === $parsed || $parsed >= count( $blueprint->credentials ) || ! is_array( $value ) || array_is_list( $value )
				|| array_diff( array_keys( $value ), $allowed_keys ) ) {
				throw new InvalidArgumentException();
			}
			$entries[ $parsed ] = $value;
		}

		return $entries;
	}

	/**
	 * Project one reviewed Blueprint plan item into display-safe table row data.
	 *
	 * @param list<PackageProviderChoice>|null $provider_list
	 * @return array<string, mixed>
	 */
	private function row( BlueprintPlanItem $item, ?int $credential_ordinal = null, ?string $selected_credential_id = null, bool $credential_recovery = false, ?array &$provider_list = null ): array {
		$can_adopt_row = TargetPackageAction::ADOPT !== $item->action || $this->can_adopt_package_type( $item->package->type );
		$reason        = $item->reason->message();
		$reason_html   = $this->reason_html( $item->reason );
		if ( TargetPackageAction::ADOPT === $item->action && TargetPackageReason::NONE === $item->reason ) {
			$verified_repository = $item->verified_repository ?? $item->package->repository;
			if ( ! $can_adopt_row ) {
				/* translators: %s: verified repository reference. */
				$reason = sprintf( __( 'Repository %s verified; existing files and activation remain unchanged.', 'ran-booster' ), $verified_repository );
			} elseif ( null !== $item->package->release_configuration && null === $item->package->selection ) {
				/* translators: %s: verified repository reference. */
				$reason = sprintf( __( 'Repository %s verified. Release readiness will be checked when applying; files and activation will be preserved.', 'ran-booster' ), $verified_repository );
			} else {
				/* translators: %s: verified repository reference. */
				$reason = sprintf( __( 'Repository %s verified; ready to connect. Existing files and activation will be preserved.', 'ran-booster' ), $verified_repository );
			}
			$reason_html = esc_html( $reason );
		}
		$row = array(
			'name'         => $item->package->display_name,
			'identifier'   => $item->package->identifier,
			'type'         => 'plugin' === $item->package->type ? __( 'Plugin', 'ran-booster' ) : __( 'Theme', 'ran-booster' ),
			'package_type' => $item->package->type,
			'action'       => $item->action->value,
			'reason'       => $reason,
			'reason_html'  => $reason_html,
			'provider'     => $item->package->provider,
			'source'       => array(
				'provider_label' => $this->provider_label( $item->package->provider ),
				'repository'     => $item->package->repository,
				'kind'           => null === $item->package->release_configuration ? 'branch' : 'release_asset',
				'branch'         => null === $item->package->release_configuration ? $item->package->branch : null,
				'subdirectory'   => $item->package->subdirectory,
				'channel'        => $item->package->release_configuration?->channel(),
			),
		);
		if ( TargetPackageAction::ADOPT === $item->action ) {
			if ( ! $can_adopt_row ) {
				$row['adopt_unavailable_reason'] = 'plugin' === $item->package->type
					? __( 'Connecting an existing plugin requires permission to install and update plugins on this site.', 'ran-booster' )
					: __( 'Connecting an existing theme requires permission to install and update themes on this site.', 'ran-booster' );
			}
			$installed = $this->installed_package_identity( $item->package );
			if ( null !== $installed ) {
				if ( '' !== $installed['name'] ) {
					$row['installed_name'] = $installed['name'];
				}
				$expected_repository_url = null !== $item->verified_repository
					? $item->verified_web_url
					: $this->provider_repository_web_url(
						$item->package->provider,
						$item->package->repository,
						$item->package->provider_repository_id,
						$selected_credential_id
					);
				$update_uri_warning      = self::update_uri_mismatch_warning(
					$installed['update_uri'],
					$expected_repository_url,
					$item->verified_repository ?? $item->package->repository
				);
				if ( null !== $update_uri_warning ) {
					$row['update_uri_warning'] = $update_uri_warning;
				}
			}
		}
		if ( null !== $item->release_review ) {
			$row['release_review'] = $item->release_review;
		}
		if ( null !== $credential_ordinal ) {
			$row['credential_ordinal'] = $credential_ordinal;
		}
		if ( $credential_recovery ) {
			$row['credential_recovery'] = true;
		}

		if ( null === $credential_ordinal
			&& ( TargetPackageReason::CREDENTIAL_REQUIRED === $item->reason
				|| ( null !== $selected_credential_id && '' !== $selected_credential_id
					&& in_array( $item->action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT, TargetPackageAction::BLOCKED ), true ) ) ) ) {
			$provider_list   ??= $this->provider_settings->build_package_list();
			$row['credential'] = array(
				'choices'      => $this->credential_choices( $item->package->provider, $provider_list ),
				'selected_id'  => $selected_credential_id,
				'settings_url' => ProviderTabLinks::link( $this->links, AdminRoutes::admin_url(), $item->package->provider, '&view=credentials' ),
			);
		}

		return $row;
	}

	/**
	 * One codes-only line per applied row. The slug is derived as Core derives a stored package's slug, from an
	 * identifier that passed Core's package-identifier validation when the Blueprint was read.
	 */
	private function log_apply_result( ?BlueprintPackage $package, string $status, string $credential_state ): void {
		try {
			$slug = null === $package ? null : PackageDirectory::installation_slug( PackageDirectory::installed_slug( $package->type, $package->identifier ), null );
		} catch ( InvalidArgumentException ) {
			$slug = null;
		}
		BoosterLogger::log(
			'Blueprint package apply finished.',
			array_filter(
				array(
					'operation'    => 'portability_apply',
					'outcome_code' => $status,
					'state'        => $credential_state,
					'package_slug' => $slug,
				)
			)
		);
	}

	/** @return array{status:string,message:string,category?:string} */
	private function apply_failure( Throwable $failure ): array {
		BoosterLogger::log_exception(
			'portability package apply failed',
			$failure,
			array(
				'operation' => 'portability_apply',
				'step'      => 'apply',
			)
		);

		if ( $failure instanceof LocalSecretStoreUnavailable ) {
			return array(
				'status'           => 'failed',
				'category'         => LocalSecretStoreUnavailable::CATEGORY,
				'message'          => __( 'Target credential storage is unavailable. Configure secure storage, then review and apply this row again.', 'ran-booster' ),
				'credential_state' => 'unavailable',
			);
		}

		return array(
			'status'  => 'failed',
			'message' => $failure instanceof PackageStorageFailure
				? $failure->getMessage()
				: __( 'Booster could not apply this package. Review the Blueprint again and check repository access.', 'ran-booster' ),
		);
	}

	private function provider_label( string $provider_code ): string {
		try {
			return $this->provider_settings->provider_label( $provider_code );
		} catch ( Throwable ) {
			return $provider_code;
		}
	}

	/** @return array{name:string,update_uri:string}|null */
	private function installed_package_identity( BlueprintPackage $package ): ?array {
		try {
			return $this->application->installed_package_identity( $package );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function provider_repository_web_url(
		string $provider_code,
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string {
		try {
			return $this->application->resolve_provider_repository_web_url(
				$provider_code,
				$locator,
				$provider_repository_id,
				$credential_id
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Warns when an installed package's Update URI header points to a different host or repository than the Blueprint target.
	 */
	private static function update_uri_mismatch_warning( string $update_uri, ?string $expected_repository_url, string $target_repository ): ?string {
		$trimmed = trim( $update_uri );
		if ( '' === $trimmed || 'false' === strtolower( $trimmed ) || null === $expected_repository_url ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Matches ProviderMetadata normalization without WordPress URL wrappers.
		$expected = parse_url( $expected_repository_url );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Matches ProviderMetadata normalization without WordPress URL wrappers.
		$actual = parse_url( $trimmed );
		if ( is_array( $expected ) && is_array( $actual )
			&& in_array( strtolower( $actual['scheme'] ?? '' ), array( 'https', 'http' ), true )
			&& ! array_intersect_key( $actual, array_flip( array( 'user', 'pass', 'query', 'fragment' ) ) ) ) {
			$expected_port = isset( $expected['port'] ) && 443 !== (int) $expected['port'] ? ':' . $expected['port'] : '';
			$actual_scheme = strtolower( $actual['scheme'] ?? '' );
			$actual_port   = isset( $actual['port'] )
				&& ! ( 'https' === $actual_scheme && 443 === (int) $actual['port'] )
				&& ! ( 'http' === $actual_scheme && 80 === (int) $actual['port'] )
				? ':' . $actual['port']
				: '';
			$expected_host = strtolower( $expected['host'] ?? '' ) . $expected_port;
			$actual_host   = strtolower( $actual['host'] ?? '' ) . $actual_port;
			$expected_path = '/' . trim( $expected['path'] ?? '', '/' );
			$actual_path   = '/' . trim( (string) preg_replace( '#\.git/?\z#iD', '', $actual['path'] ?? '' ), '/' );
			if ( '' !== $expected_host && $expected_host === $actual_host && 0 === strcasecmp( $expected_path, $actual_path ) ) {
				return null;
			}
		}
		$scrubbed = function_exists( 'wp_check_invalid_utf8' )
			? wp_check_invalid_utf8( $trimmed, true )
			: ( function_exists( 'mb_scrub' ) ? mb_scrub( $trimmed, 'UTF-8' ) : $trimmed );
		$clean    = (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $scrubbed );
		$safe_uri = function_exists( 'mb_strcut' )
			? mb_strcut( $clean, 0, 255, 'UTF-8' )
			: substr( $clean, 0, 255 );

		return sprintf(
			/* translators: 1: installed package Update URI header value, 2: verified target repository locator. */
			__( 'Warning: the installed package’s Update URI (%1$s) points to a different source than %2$s. Confirm this is the right package before connecting.', 'ran-booster' ),
			$safe_uri,
			$target_repository
		);
	}

	/** Whether a review row can change or become actionable through a repository credential decision. */
	private static function credential_actionable_item( BlueprintPlanItem $item ): bool {
		if ( in_array( $item->action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT ), true ) ) {
			return true;
		}
		if ( TargetPackageAction::BLOCKED !== $item->action ) {
			return false;
		}

		return in_array(
			$item->reason,
			array(
				TargetPackageReason::CREDENTIAL_REQUIRED,
				TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE,
				TargetPackageReason::REPOSITORY_ACCESS_FAILED,
				TargetPackageReason::PREVIEW_RATE_LIMITED,
				TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED,
				TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE,
			),
			true
		);
	}

	/**
	 * @param list<PackageProviderChoice> $provider_list
	 * @return list<array{id:string,label:string,source:string}>
	 */
	private function credential_choices( string $provider, array $provider_list ): array {

		foreach ( $provider_list as $candidate ) {
			if ( ( $candidate['code'] ?? null ) === $provider && is_array( $candidate['credential_profiles'] ?? null ) ) {
				return array_values( array_filter( $candidate['credential_profiles'], static fn ( array $credential ): bool => 'file' === ( $credential['source'] ?? null ) ) );
			}
		}

		return array();
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @param list<array<string, mixed>> $credentials
	 * @param array<string,array{minimum:?string,declared:int,not_declared:int,missing:int}> $requirements_summary
	 * @param list<string> $provider_trust_notices
	 * @param list<int>|null $selected_rows
	 * @param list<int>|null $offered_rows
	 */
	private function render_review( array $rows, array $credentials = array(), array $requirements_summary = array(), array $provider_trust_notices = array(), ?array $selected_rows = null, ?int $next_review_start = null, int $current_review_start = 0, string $credentials_digest = '', ?array $offered_rows = null ): string {

		$portability_review_rows               = $rows;
		$portability_requirements_summary      = $requirements_summary;
		$portability_credential_rows           = $credentials;
		$non_bundled_provider_trust_notices    = $provider_trust_notices;
		$portability_selected_rows             = $selected_rows;
		$portability_offered_rows              = $offered_rows;
		$portability_next_review_start         = $next_review_start;
		$portability_current_review_start      = $current_review_start;
		$portability_review_credentials_digest = $credentials_digest;
		try {
			$provider_extensions = $this->provider_settings->provider_extensions();
		} catch ( Throwable ) {
			$provider_extensions = array();
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';

		return (string) ob_get_clean();
	}

	/** @return list<string> */
	private function provider_trust_notices( PackageBlueprint $blueprint ): array {
		$codes = array();
		foreach ( $blueprint->credentials as $credential ) {
			$codes[ $credential->provider ] = true;
		}
		foreach ( $blueprint->packages as $package ) {
			$codes[ $package->provider ] = true;
		}

		$notices = array();
		foreach ( array_keys( $codes ) as $provider_code ) {
			try {
				$notice = $this->provider_settings->provider_trust_notice( $provider_code );
			} catch ( Throwable ) {
				$notice = null;
			}
			if ( is_string( $notice ) && '' !== $notice ) {
				$notices[ $notice ] = $notice;
			}
		}

		return array_values( $notices );
	}

	/**
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}>                                                         $decisions
	 * @param list<BlueprintPlanItem>                                                                                                       $items
	 * @param list<PackageProviderChoice>|null                                                                                              $provider_list
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string,expected:string,has_expected?:bool,review_nonce?:?string}> $lookup_decisions
	 * @return list<array<string, mixed>>
	 */
	private function credential_rows( PackageBlueprint $blueprint, array $decisions, array $items, ?array $provider_list = null, array $lookup_decisions = array() ): array {
		$providers = array();
		try {

			$provider_list ??= $this->provider_settings->build_package_list();
		} catch ( Throwable ) {
			$provider_list = array();
		}
		foreach ( $provider_list as $provider ) {
			if ( is_string( $provider['code'] ?? null ) ) {
				$providers[ $provider['code'] ] = $provider;
			}
		}
		$rows          = array();
		$storage_ready = null;
		foreach ( $items as $item ) {
			if ( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE === $item->reason ) {
				$storage_ready = false;
				break;
			}
		}
		foreach ( $blueprint->credentials as $ordinal => $credential ) {
			$provider    = $providers[ $credential->provider ] ?? array();
			$kind_labels = is_array( $provider['credential_kind_labels'] ?? null ) ? $provider['credential_kind_labels'] : array();
			$identity    = array(
				'ordinal'        => $ordinal,
				'provider'       => $credential->provider,
				'provider_label' => is_string( $provider['label'] ?? null ) ? $provider['label'] : $credential->provider,
				'label'          => $credential->label,
				'kind'           => $credential->kind,
				'kind_label'     => is_string( $kind_labels[ $credential->kind ] ?? null ) ? $kind_labels[ $credential->kind ] : $credential->kind,
				'settings_url'   => ProviderTabLinks::link( $this->links, AdminRoutes::admin_url(), $credential->provider, '&view=credentials' ),
			);
			if ( $credential->public_lookup ) {
				// A dual-use credential also gets this card; its decision is separate from the package decision.
				$lookup          = is_array( $provider['public_lookup'] ?? null ) ? $provider['public_lookup'] : array();
				$current         = (string) ( $lookup['configured_id'] ?? '' );
				$lookup_decision = $lookup_decisions[ $ordinal ] ?? null;
				if ( is_array( $lookup_decision ) && true === ( $lookup_decision['has_expected'] ?? false ) && $lookup_decision['expected'] !== $current ) {
					$lookup_decision = null;
				}
				$decision_required = ! empty( $provider['provider_default_public_lookup_profile'] );
				if ( $decision_required ) {
					$storage_ready ??= $this->application->credential_storage_ready();
				}
				$import_unavailable = $decision_required && false === $storage_ready;
				$submitted_action   = $lookup_decision['action'] ?? null;
				if ( $import_unavailable && BlueprintCredentialAction::IMPORT === $submitted_action ) {
					$submitted_action = null;
				}
				$reviewed_action = $submitted_action ?? BlueprintCredentialAction::LEAVE;
				$reviewed_target = BlueprintCredentialAction::TARGET === $reviewed_action ? ( $lookup_decision['target_id'] ?? null ) : null;
				$rows[]          = $identity + array(
					'role'                 => 'lookup',
					'decision_required'    => $decision_required,
					'import_unavailable'   => $import_unavailable,
					'storage_settings_url' => $import_unavailable && current_user_can( 'manage_options' ) ? $this->storage_settings_url() : null,
					'current_id'           => $current,
					'current_label'        => (string) ( $lookup['configured_label'] ?? '' ),
					'action'               => $submitted_action?->value,
					'target_id'            => $lookup_decision['target_id'] ?? null,
					'review_nonce'         => $decision_required
						? wp_create_nonce( $this->lookup_review_nonce_action( $blueprint, $ordinal, $credential, $reviewed_action, $reviewed_target, $current ) )
						: null,
					'lookup_review_nonce'  => $decision_required
						? wp_create_nonce( $this->ajax_lookup_review_nonce_action( $blueprint, $ordinal, $credential, $current ) )
						: null,
					'target_choices'       => array_values(
						array_filter(
							$provider['credential_profiles'] ?? array(),
							fn ( array $candidate ): bool => ! empty( $candidate['configured'] ) && ( $candidate['id'] ?? null ) !== $current
								&& $this->application->accepts_lookup_profile( $credential->provider, (string) ( $candidate['id'] ?? '' ) )
						)
					),
				);
			}
			if ( array() === $credential->packages ) {
				continue;
			}
			$packages       = array();
			$proposed_count = 0;
			$recovery_count = 0;
			foreach ( $blueprint->packages as $package_row => $package ) {
				if ( in_array(
					array(
						'type'       => $package->type,
						'identifier' => $package->identifier,
					),
					$credential->packages,
					true
				) ) {
					$projected  = array(
						'name' => $package->display_name,
						'type' => 'plugin' === $package->type ? __( 'Plugin', 'ran-booster' ) : __( 'Theme', 'ran-booster' ),
					);
					$packages[] = $projected;
					$item       = $items[ $package_row ] ?? null;
					$action     = $item?->action->value;
					$can_adopt  = ! $item instanceof BlueprintPlanItem
						|| TargetPackageAction::ADOPT !== $item->action
						|| $this->can_adopt_package_type( $item->package->type );
					if ( 'managed' === $action ) {
						++$recovery_count;
					} elseif ( $can_adopt && ( null === $item || self::credential_actionable_item( $item ) ) ) {
						++$proposed_count;
					}
				}
			}
			$decision = $decisions[ $ordinal ] ?? null;
			$rows[]   = $identity + array(
				'packages'          => $packages,
				'decision_required' => 0 < $proposed_count || 0 < $recovery_count,
				'proposed_count'    => $proposed_count,
				'recovery_count'    => $recovery_count,
				'action'            => $decision['action']->value ?? null,
				'target_id'         => $decision['target_id'] ?? null,
				'target_choices'    => array_values( array_filter( $provider['credential_profiles'] ?? array(), static fn ( array $candidate ): bool => 'file' === ( $candidate['source'] ?? null ) ) ),
			);
		}

		return $rows;
	}

	private function credential_ordinal_for_package( PackageBlueprint $blueprint, BlueprintPackage $package ): ?int {
		foreach ( $blueprint->credentials as $ordinal => $credential ) {
			if ( $credential->provider === $package->provider
				&& in_array(
					array(
						'type'       => $package->type,
						'identifier' => $package->identifier,
					),
					$credential->packages,
					true
				) ) {
				return $ordinal;
			}
		}

		return null;
	}

	private function can_adopt_package_type( string $type ): bool {
		return current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' )
			&& current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
	}

	/** Return sanitized review-row HTML, linking actionable admin destinations only when the current user can open them. */
	private function reason_html( TargetPackageReason $reason ): string {
		$plugins_capability = is_multisite() ? 'manage_network_plugins' : 'activate_plugins';
		$linked             = match ( $reason ) {
			TargetPackageReason::BRANCH_SOURCES_PAUSED => array(
				/* translators: 1: opening link tag to Branch sources in Settings, or nothing; 2: closing link tag, or nothing. */
				__( 'Branch sources are turned off on this site. Enable them in %1$sSettings%2$s → General or define RAN_BOOSTER_ALLOW_BRANCH_SOURCES, then review again.', 'ran-booster' ),
				current_user_can( 'manage_options' ) ? AdminRoutes::admin_url() . '?page=ran-booster-settings#ran-booster-general-branch_sources' : null,
			),
			TargetPackageReason::LOCK_UNAVAILABLE => array(
				/* translators: 1: opening link tag to Activity, or nothing; 2: closing link tag, or nothing. */
				__( 'Another package operation is using the WordPress updater lock. Wait for it to finish, check %1$sActivity%2$s for a pending recovery, then retry.', 'ran-booster' ),
				current_user_can( 'manage_options' ) ? AdminRoutes::admin_url() . '?page=ran-booster&tab=troubleshooting&panel=activity' : null,
			),
			TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE => array(
				/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
				__( 'Another deployment plugin is active or active plugin state could not be verified. Deactivate %1$sconflicting deployment plugins%2$s before continuing.', 'ran-booster' ),
				current_user_can( $plugins_capability ) ? AdminRoutes::admin_url( 'plugins.php' ) : null,
			),
			TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE => array(
				/* translators: 1: opening link tag to Secure credential storage in Settings, or nothing; 2: closing link tag, or nothing. */
				__( 'Target credential storage is unavailable. Configure %1$ssecure storage%2$s, then review and apply this row again.', 'ran-booster' ),
				current_user_can( 'manage_options' ) ? $this->storage_settings_url() : null,
			),
			default => null,
		};
		if ( null === $linked || null === $linked[1] || '' === trim( $linked[1] ) ) {
			return esc_html( $reason->message() );
		}

		return wp_kses( self::linked_warning_markup( $linked[0], $linked[1] ), self::ALLOWED_INLINE_LINK_HTML );
	}

	private function storage_settings_url(): string {
		return AdminRoutes::admin_url() . '?page=ran-booster-settings#ran-booster-storage';
	}
}
