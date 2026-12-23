<?php
/**
 * Installs verified first-party Booster extensions from Core's fixed catalogue.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use Closure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PreparedArtifact;
use RAN\Logging\BoosterLogger;
use RAN\PackageArtifactLimit;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\PluginFileIdentifier;
use RAN\UpdaterSupport\V1\TemporaryArchive;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;
use ZipArchive;

/** Installs only the exact release selected by Core's fixed catalogue. */
final class ExtensionInstaller {
	/** Core follows one HTTPS redirect without a provider host allow-list, matching BranchArchiveTransfer. */
	private const int ARCHIVE_REDIRECT_LIMIT = 1;

	/** @var list<int> */
	private const array REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );

	/** @var Closure(): list<array<string, mixed>> */
	private Closure $catalogue;

	/** @param callable(): list<array<string, mixed>> $catalogue */
	public function __construct(
		private WordPressUpdaterLock $lock,
		private WordPressCorePackageExecutor $executor,
		callable $catalogue
	) {
		$this->catalogue = Closure::fromCallable( $catalogue );
	}

	/** Return a closed result vocabulary; never expose paths or remote errors. */
	public function install( string $id ): string {
		$extension       = null;
		$attempted       = false;
		$result          = 'failed';
		$caught          = null;
		$failure_context = array();
		try {
			$extension = $this->find( $id );
			if ( null === $extension ) {
				$failure_context = array(
					'step'  => 'catalogue',
					'event' => 'extension_unavailable',
				);
				throw new RuntimeException( 'Selected extension unavailable.' );
			}
			if ( ! $extension['compatible'] ) {
				return 'incompatible';
			}
			if ( 'Not installed' !== $extension['state'] ) {
				return 'already_installed';
			}
			$failure_context = array( 'step' => 'preflight' );
			PackageMutationGuard::assert_filesystem_mutation_allowed();
			$failure_context = array();
			$maximum_bytes   = PackageArtifactLimit::resolve();
			$result          = TemporaryArchive::with_archive(
				static fn (): string => wp_tempnam( 'ran-extension-' ),
				function ( string $path, int $limit ) use ( $extension, &$failure_context ): void {
					$this->download( $extension, $path, $limit, $failure_context );
				},
				function ( string $path, string $digest ) use ( $id, $extension, $maximum_bytes, &$attempted, &$failure_context ): string {
					$identity = PreparedArtifact::regular_file_identity( $path );
					if ( null === $identity ) {
						$failure_context = array(
							'step'  => 'temporary_archive',
							'event' => 'invalid_artifact_identity',
						);
						throw new RuntimeException( 'Invalid temporary artifact.' );
					}
					$artifact = new PreparedArtifact(
						$path,
						$extension['id'],
						$extension['release_version'],
						$digest,
						$identity['device'],
						$identity['inode'],
						$identity['size'],
						$identity['permissions'],
						$identity['links']
					);
					$artifact->assert_unchanged();
					$failure_context = array( 'step' => 'validate_archive' );
					$this->validate_archive( $path, $extension, $maximum_bytes );
					$failure_context = array();
					return $this->lock->run(
						function () use ( $id, $extension, $artifact, &$attempted, &$failure_context ): string {
							$current = $this->find( $id );
							if ( null === $current || ! $current['compatible'] ) {
								return 'incompatible';
							}
							if ( 'Not installed' !== $current['state'] ) {
								return 'already_installed';
							}
							foreach ( array( 'id', 'plugin', 'release_version', 'asset_url', 'asset_sha256' ) as $key ) {
								if ( $current[ $key ] !== $extension[ $key ] ) {
									$failure_context = array(
										'step'  => 'verify_catalogue',
										'event' => 'catalogue_changed',
									);
									return 'failed';
								}
							}
							$slug        = dirname( $extension['plugin'] );
							$destination = WP_PLUGIN_DIR . '/' . $slug;
							clearstatcache( true, $destination );
							if ( file_exists( $destination ) || is_link( $destination ) ) {
								return 'already_installed';
							}
							$failure_context = array( 'step' => 'preflight' );
							PackageMutationGuard::assert_filesystem_mutation_allowed();
							$failure_context = array( 'step' => 'execute' );
							$artifact->assert_unchanged();
							$attempted = true;
							$execution = $this->executor->install_plugin( $artifact, $slug, null );
							if ( ! $execution->is_successful() ) {
								$detail          = ProviderFailure::normalize_source_code( $execution->get_detail() );
								$failure_context = array(
									'step'          => 'execute',
									'branch_reason' => FailureReason::for_core( $execution->get_failure() )->value,
								) + ( null !== $detail ? array( 'source_code' => $detail ) : array() );
								return 'uncertain';
							}
							$failure_context = array( 'step' => 'verify_installed' );
							wp_clean_plugins_cache( true );
							$installed = get_plugins();
							if ( ! isset( $installed[ $extension['plugin'] ] ) || ( $installed[ $extension['plugin'] ]['Version'] ?? null ) !== $extension['release_version'] || is_plugin_active( $extension['plugin'] ) ) {
								$failure_context = array(
									'step'  => 'verify_installed',
									'event' => 'postcondition_mismatch',
								);
								return 'uncertain';
							}
							$failure_context = array();
							return 'installed';
						},
						owner_operation: 'extension_install'
					);
				},
				$maximum_bytes,
				$extension['asset_sha256']
			);
		} catch ( Throwable $failure ) {
			$caught = $failure;
			if ( $failure instanceof TemporaryArchiveException ) {
				$failure_context = array(
					'step'  => 'temporary_archive',
					'event' => $failure->reason(),
				) + $failure_context;
			}
			$uncertain_archive = $failure instanceof TemporaryArchiveException
				&& in_array( $failure->reason(), array( 'cleanup_failed', 'archive_identity_changed' ), true );
			$result            = $attempted || $uncertain_archive ? 'uncertain' : 'failed';
		}
		if ( in_array( $result, array( 'failed', 'uncertain' ), true ) ) {
			$log_context = array_filter(
				array(
					'operation'    => 'extension_install',
					'outcome_code' => $result,
					'package_slug' => $extension['id'] ?? null,
				)
			) + $failure_context;
			if ( null !== $caught ) {
				BoosterLogger::log_exception( 'Extension install failed.', $caught, $log_context );
			} else {
				BoosterLogger::log( 'Extension install failed.', $log_context );
			}
		}
		return $result;
	}

	/** @return array{id: string, plugin: string, release_version: string, asset_url: string, asset_sha256: string, compatible: bool, state: string}|null */
	private function find( string $id ): ?array {
		foreach ( ( $this->catalogue )() as $extension ) {
			if ( ( $extension['id'] ?? null ) !== $id ) {
				continue;
			}
			foreach ( array( 'id', 'plugin', 'release_version', 'asset_url', 'asset_sha256', 'state' ) as $key ) {
				if ( ! is_string( $extension[ $key ] ?? null ) ) {
					return null;
				}
			}
			if ( ! is_bool( $extension['compatible'] ?? null ) || ! PluginFileIdentifier::is_valid( $extension['plugin'] ) || ! PackageDirectory::is_valid_name( dirname( $extension['plugin'] ) ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $extension['asset_sha256'] ) ) {
				return null;
			}
			return array_intersect_key( $extension, array_flip( array( 'id', 'plugin', 'release_version', 'asset_url', 'asset_sha256', 'compatible', 'state' ) ) );
		}
		return null;
	}

	/**
	 * Stream the pinned release archive over HTTPS, validating every redirect hop before WordPress fetches it.
	 *
	 * @param array{id: string, plugin: string, release_version: string, asset_url: string, asset_sha256: string, compatible: bool, state: string} $extension
	 * @param array<string, mixed>                                                                                                              $failure_context
	 */
	private function download( array $extension, string $path, int $maximum_bytes, array &$failure_context ): void {
		$failure_context = array( 'step' => 'download' );
		$url             = $extension['asset_url'];
		if ( ! self::is_safe_https_url( $url ) ) {
			$failure_context = array(
				'step'  => 'download',
				'event' => 'invalid_asset_url',
			);
			throw new RuntimeException( 'Selected release could not be verified.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten temporary file permissions without rejecting ACL/setgid/Windows hosts.
		@chmod( $path, 0600 );

		$redirects = 0;
		$status    = 0;
		$event     = null;
		while ( true ) {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 60,
					'redirection'         => 0,
					'reject_unsafe_urls'  => true,
					'stream'              => true,
					'filename'            => $path,
					'limit_response_size' => $maximum_bytes + 1,
				)
			);
			if ( is_wp_error( $response ) ) {
				$failure_context = array( 'step' => 'download' ) + BoosterLogger::wp_http_error_context( $response );
				throw new RuntimeException( 'Selected release could not be verified.' );
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( ! in_array( $status, self::REDIRECT_STATUSES, true ) ) {
				break;
			}
			if ( self::ARCHIVE_REDIRECT_LIMIT <= $redirects ) {
				$event = 'archive_redirect_limit';
				break;
			}
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( ! self::is_safe_https_url( $location ) ) {
				$event = 'invalid_redirect_location';
				break;
			}
			++$redirects;
			$url = $location;
		}
		if ( 200 !== $status ) {
			$http_failure     = new RuntimeException( 'Selected release could not be verified.', $status );
			$provider_failure = ProviderFailure::from_throwable( $http_failure );
			$failure_context  = array( 'step' => 'download' )
				+ ( null !== $event ? array( 'event' => $event ) : array() )
				+ ( $status >= 100 && $status <= 599 ? array( 'http_status' => $status ) : array() )
				+ ( null !== $provider_failure ? array( 'reason' => $provider_failure->reason ) : array() );
			throw $http_failure;
		}
		$failure_context = array();
	}

	/** @phpstan-assert-if-true non-empty-string $url */
	private static function is_safe_https_url( mixed $url ): bool {
		if ( ! is_string( $url ) || '' === $url || trim( $url ) !== $url ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Trust-boundary validation rejects malformed URLs using native parse_url semantics before admitting HTTPS artifacts.
		$parts = parse_url( $url );

		return false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& '' !== (string) ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['fragment'] );
	}

	/** @param array{id: string, plugin: string, release_version: string, asset_url: string, asset_sha256: string, compatible: bool, state: string} $extension */
	private function validate_archive( string $path, array $extension, int $maximum_bytes ): void {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY | ZipArchive::CHECKCONS ) ) {
			throw new RuntimeException( 'Invalid selected release archive.' );
		}
		$prefix              = dirname( $extension['plugin'] ) . '/';
		$plugin_header_valid = false;
		$has_plugin_file     = false;
		try {
			$total_size = 0;
			$entries    = array();
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
			$count_failure = ArchiveSafety::entry_count_failure( $zip->numFiles );
			if ( null !== $count_failure ) {
				throw new RuntimeException( 'archive_empty' === $count_failure ? 'Release archive is empty.' : 'Too many release archive entries.' );
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
			for ( $i = 0; $i < $zip->numFiles; ++$i ) {
				$name  = $zip->getNameIndex( $i );
				$entry = is_string( $name ) ? ArchiveSafety::normalize_path( $name ) : null;
				if ( null === $entry || ! str_starts_with( $name, $prefix ) ) {
					throw new RuntimeException( 'Invalid release archive path.' );
				}
				$entries[]  = $entry;
				$opsys      = 0;
				$attributes = 0;
				if ( ! $zip->getExternalAttributesIndex( $i, $opsys, $attributes ) || null !== ArchiveSafety::entry_type_reason( $opsys, $attributes, $entry['directory'] ) ) {
					throw new RuntimeException( 'Release archive has a special entry.' );
				}
				$stat   = $zip->statIndex( $i );
				$policy = is_array( $stat ) ? ArchiveSafety::entry_policy_failure( $stat, $entry['directory'], $maximum_bytes - $total_size ) : 'entry_policy_metadata_invalid';
				if ( ! is_array( $stat ) || ! is_int( $stat['size'] ?? null ) || null !== $policy ) {
					throw new RuntimeException( 'archive_expanded_limit' === $policy ? 'Release archive is too large.' : 'Invalid release archive size.' );
				}
				if ( $entry['directory'] ) {
					continue;
				}
				$total_size += $stat['size'];
				$stream      = $zip->getStream( $name );
				if ( ! is_resource( $stream ) ) {
					throw new RuntimeException( 'Invalid release archive entry.' );
				}
				try {
					$read = 0;
					while ( ! feof( $stream ) && $read <= $stat['size'] ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Stream the ZIP member in bounded chunks to enforce its declared expanded size.
						$chunk = fread( $stream, 65536 );
						if ( false === $chunk ) {
							throw new RuntimeException( 'Invalid release archive entry.' );
						}
						$read += strlen( $chunk );
					}
					if ( $read !== $stat['size'] ) {
						throw new RuntimeException( 'Invalid release archive entry size.' );
					}
				} finally {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native stream opened for this ZIP member.
					fclose( $stream );
				}
				if ( $entry['path'] === $extension['plugin'] ) {
					$has_plugin_file     = true;
					$header              = $zip->getFromIndex( $i, WordPressHeaders::MAX_BYTES );
					$headers             = is_string( $header ) ? WordPressHeaders::parse(
						$header,
						array(
							'Name'    => 'Plugin Name',
							'Version' => 'Version',
						)
					) : array();
					$plugin_header_valid = 1 === count( $headers['Name'] ?? array() ) && '' !== $headers['Name'][0] && array( $extension['release_version'] ) === ( $headers['Version'] ?? null );
				}
			}
			if ( null !== ArchiveSafety::collision_failure( $entries ) ) {
				throw new RuntimeException( 'Duplicate release archive entry.' );
			}
		} finally {
			$zip->close();
		}
		if ( ! $plugin_header_valid || ! $has_plugin_file ) {
			throw new RuntimeException( 'Missing selected extension entry.' );
		}
	}
}
