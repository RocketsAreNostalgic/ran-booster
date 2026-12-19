<?php
/**
 * HTTP archive transfer, redirect/retry guard, and validator outcome mapping for Branch deployments.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\WPBranchUpdater\V1\Archive\ArchiveOffer;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use RuntimeException;
use Throwable;

/**
 * Owns HTTPS archive download, single-redirect and authorization guarding, bounded retry/rate-limit
 * parsing, provider head verification, and archive validator outcome mapping.
 *
 * @internal Shared by branch deployments and Return-to-Branch preview/execution.
 */
final readonly class BranchArchiveTransfer {

	public const VALIDATOR_OUTCOMES = array(
		ArchiveValidator::CODE_ZIP_UNAVAILABLE           => DeploymentOutcome::CODE_DEPLOYMENT_ZIP_EXTENSION_MISSING,
		ArchiveValidator::CODE_ZIP_INVALID               => DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID,
		ArchiveValidator::CODE_ENTRY_LIMIT               => DeploymentOutcome::CODE_ARCHIVE_ENTRY_LIMIT,
		ArchiveValidator::CODE_ENTRY_INVALID             => DeploymentOutcome::CODE_ARCHIVE_ENTRY_INVALID,
		ArchiveValidator::CODE_PATH_UNSAFE               => DeploymentOutcome::CODE_ARCHIVE_PATH_UNSAFE,
		ArchiveValidator::CODE_PATH_COLLISION            => DeploymentOutcome::CODE_ARCHIVE_PATH_COLLISION,
		ArchiveValidator::CODE_LAYOUT_INVALID            => DeploymentOutcome::CODE_ARCHIVE_LAYOUT_INVALID,
		ArchiveValidator::CODE_ENTRY_UNSUPPORTED         => DeploymentOutcome::CODE_ARCHIVE_ENTRY_UNSUPPORTED,
		ArchiveValidator::CODE_ENTRY_ENCRYPTED           => DeploymentOutcome::CODE_ARCHIVE_ENCRYPTED,
		ArchiveValidator::CODE_COMPRESSED_TOO_LARGE      => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
		ArchiveValidator::CODE_SUBDIRECTORY_MISSING      => DeploymentOutcome::CODE_PACKAGE_SUBDIRECTORY_MISSING,
		ArchiveValidator::CODE_PACKAGE_IDENTITY          => DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH,
		ArchiveValidator::CODE_HEADER_UNREADABLE         => DeploymentOutcome::CODE_PACKAGE_HEADER_UNREADABLE,
		ArchiveValidator::CODE_VERSION_INVALID           => DeploymentOutcome::CODE_PACKAGE_VERSION_INVALID,
		ArchiveValidator::CODE_COMPATIBILITY_INVALID     => DeploymentOutcome::CODE_PACKAGE_COMPATIBILITY_INVALID,
		ArchiveValidator::CODE_REQUIRES_NEWER_PHP        => DeploymentOutcome::CODE_PACKAGE_REQUIRES_NEWER_PHP,
		ArchiveValidator::CODE_REQUIRES_NEWER_WP         => DeploymentOutcome::CODE_PACKAGE_REQUIRES_NEWER_WORDPRESS,
		ArchiveValidator::CODE_EXPANDED_TOO_LARGE        => DeploymentOutcome::CODE_ARCHIVE_EXPANDED_TOO_LARGE,
		ArchiveValidator::CODE_PLUGIN_MISSING            => DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING,
		ArchiveValidator::CODE_THEME_MISSING             => DeploymentOutcome::CODE_PACKAGE_THEME_MISSING,
		ArchiveValidator::CODE_MULTIPLE_PLUGINS          => DeploymentOutcome::CODE_PACKAGE_MULTIPLE_PLUGINS,
		ArchiveValidator::CODE_HEADER_MISSING            => DeploymentOutcome::CODE_PACKAGE_HEADER_MISSING,
		ArchiveValidator::CODE_VERSION_MISSING           => DeploymentOutcome::CODE_PACKAGE_VERSION_MISSING,
		ArchiveValidator::CODE_MULTIPLE_ROOTS            => DeploymentOutcome::CODE_ARCHIVE_LAYOUT_INVALID,
		ArchiveValidator::CODE_PACKAGE_DIRECTORY_MISSING => DeploymentOutcome::CODE_ARCHIVE_LAYOUT_INVALID,
		ArchiveValidator::CODE_THEME_IDENTITY_MISMATCH   => DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH,
		ArchiveValidator::CODE_FILE_PARENT_COLLISION     => DeploymentOutcome::CODE_ARCHIVE_PATH_COLLISION,
		ArchiveValidator::CODE_PACKAGE_TYPE_MISMATCH     => DeploymentOutcome::CODE_PACKAGE_TYPE_MISMATCH,
	);

	private const int DOWNLOAD_TIMEOUT  = 120;
	private const int DOWNLOAD_ATTEMPTS = 2;
	private const int RETRY_AFTER_CAP   = 5;

	/** Core follows one archive redirect and keeps no provider host list, so a longer chain is refused. */
	private const int ARCHIVE_REDIRECT_LIMIT = 1;

	/** Fixed PreparedArchive cleanup failure messages until wp-branch-updater emits typed cleanup exceptions. */
	private const array PREPARED_ARCHIVE_CLEANUP_MESSAGES = array(
		'Rejected archive could not be cleaned safely.',
		'Rejected archive replacement could not be cleaned safely.',
		'Cannot safely remove archive.',
	);

	/** Fixed PreparedArchive staging-directory and temp-file creation failure messages. */
	private const array PREPARED_ARCHIVE_TEMP_FILE_MESSAGES = array(
		'Archive directory is unsafe.',
		'Cannot create private archive directory.',
		'Archive directory ownership is invalid.',
		'Archive directory is not private.',
		'Archive directory is not writable.',
		'Cannot create private archive file.',
		'Private archive identity is invalid.',
	);

	/**
	 * Download and validate one branch archive through PreparedArchive::download_and_validate().
	 *
	 * @param array<string, mixed>                           $log_context
	 * @param (callable(Throwable): never)|null              $on_provider_failure
	 * @param (callable(ProviderPreparedArchive): void)|null $on_provider_archive
	 * @param (callable(string): void)|null                  $on_cleanup_displacement
	 * @return array{artifact: PreparedArchive, provider_archive: ProviderPreparedArchive}
	 */
	public static function prepare_validated_archive(
		ProviderRegistry $providers,
		ProviderCode $provider,
		ArchiveRequest $archive_request,
		BranchDeploymentDeclaration $deployment,
		int $maximum_artifact_bytes,
		array $log_context = array(),
		?callable $on_provider_failure = null,
		bool $check_destination_readiness = true,
		?callable $on_provider_archive = null,
		?callable $on_cleanup_displacement = null
	): array {
		$fail_provider = static function ( Throwable $failure ) use ( $on_provider_failure ): never {
			if ( null !== $on_provider_failure ) {
				$on_provider_failure( $failure );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only the closed outcome code is transported.
			throw new AdmittedBranchStageFailure( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
		};

		try {
			$provider_archive = $providers->get( $provider )->prepare_archive( $archive_request );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure( 'branch provider archive request failed', $failure, $log_context + array( 'step' => 'prepare_archive' ) );
			$fail_provider( $failure );
		}

		if ( null !== $on_provider_archive ) {
			$on_provider_archive( $provider_archive );
		}

		$record_displacement      = static function ( ?string $displaced ) use ( $on_cleanup_displacement ): void {
			if ( null !== $on_cleanup_displacement && null !== $displaced && DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED !== $displaced && DeploymentOutcome::is_valid_code( $displaced ) ) {
				$on_cleanup_displacement( $displaced );
			}
		};
		$provider_archive_cleaned = false;
		$cleanup_provider_archive = static function ( ?string $displaced = null ) use ( $provider_archive, &$provider_archive_cleaned, $record_displacement ): void {
			if ( $provider_archive_cleaned ) {
				return;
			}
			$provider_archive_cleaned = true;
			try {
				$provider_archive->cleanup();
			} catch ( Throwable ) {
				$record_displacement( $displaced );
				self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
			}
		};

		try {
			$resolved_ref = $provider_archive->get_resolved_ref();
			if ( '' === $resolved_ref || trim( $resolved_ref ) !== $resolved_ref || strlen( $resolved_ref ) > 191 || preg_match( '/[[:cntrl:]]/', $resolved_ref ) === 1 ) {
				self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
			}
			if ( ( null !== $deployment->expected_head && ! hash_equals( $deployment->expected_head, $resolved_ref ) ) || ( null !== $archive_request->selected_commit && ! hash_equals( $archive_request->selected_commit, $resolved_ref ) ) ) {
				self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
			}
		} catch ( AdmittedBranchStageFailure $failure ) {
			$cleanup_provider_archive( $failure->outcome_code );
			throw $failure;
		} catch ( Throwable $failure ) {
			$cleanup_provider_archive( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
			$fail_provider( $failure );
		}

		try {
			AdmittedBranchHostAdapter::assert_local_readiness( $deployment, $maximum_artifact_bytes, $check_destination_readiness );
		} catch ( Throwable $failure ) {
			$cleanup_provider_archive( $failure instanceof AdmittedBranchStageFailure ? $failure->outcome_code : null );
			throw $failure;
		}

		$offer = new ArchiveOffer(
			$provider->value,
			$deployment->repository_id,
			$resolved_ref,
			static function ( string $destination, int $provider_maximum_artifact_bytes ) use ( $provider_archive, $archive_request, $maximum_artifact_bytes, $resolved_ref, $log_context, $cleanup_provider_archive, $fail_provider ): void {
				if ( $provider_maximum_artifact_bytes !== $maximum_artifact_bytes ) {
					self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_LIMIT_INVALID );
				}
				self::download_provider_archive( $provider_archive, $archive_request->repository, $destination, $maximum_artifact_bytes, $resolved_ref, $log_context, $cleanup_provider_archive, $fail_provider );
			},
			static function () use ( $provider_archive, $log_context, $fail_provider ): void {
				self::verify_provider_head( $provider_archive, $log_context, $fail_provider );
			}
		);

		$artifact = null;
		try {
			$artifact = PreparedArchive::download_and_validate(
				$offer,
				$deployment,
				self::archive_directory(),
				$maximum_artifact_bytes
			);
			if ( $check_destination_readiness ) {
				AdmittedBranchHostAdapter::assert_artifact_capacity( $artifact, $deployment );
			}
			return array(
				'artifact'         => $artifact,
				'provider_archive' => $provider_archive,
			);
		} catch ( AdmittedBranchStageFailure $failure ) {
			$cleanup_provider_archive( $failure->outcome_code );
			if ( $artifact instanceof PreparedArchive ) {
				self::cleanup_artifact_after_host_failure( $artifact, $failure->outcome_code, $record_displacement );
			}
			throw $failure;
		} catch ( Throwable $failure ) {
			$outcome   = self::archive_failure_outcome( $failure );
			$previous  = $failure->getPrevious();
			$displaced = DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $outcome && null !== $previous
				? ( $previous instanceof AdmittedBranchStageFailure ? $previous->outcome_code : self::archive_failure_outcome( $previous ) )
				: $outcome;
			$cleanup_provider_archive( $displaced );
			if ( $artifact instanceof PreparedArchive ) {
				self::cleanup_artifact_after_host_failure( $artifact, $displaced, $record_displacement );
			}
			for ( $cause = $failure; null !== $cause; $cause = $cause->getPrevious() ) {
				BoosterLogger::log_provider_failure( 'branch archive preparation failed', $cause, $log_context + array( 'step' => 'prepare_archive' ) );
			}
			if ( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $outcome ) {
				$record_displacement( $displaced );
			}
			$reason = DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $outcome ? null : ReasonedFailure::find( $failure )?->reason;
			self::stage_outcome( $outcome, $reason );
		}
	}

	/**
	 * Verify the provider's branch head remains current before filesystem mutation.
	 *
	 * @param array<string, mixed>       $log_context
	 * @param callable(Throwable): never $fail_provider
	 */
	public static function verify_provider_head( ProviderPreparedArchive $archive, array $log_context, callable $fail_provider ): void {
		try {
			$archive->verify_current_head();
		} catch ( AdmittedBranchStageFailure $failure ) {
			throw $failure;
		} catch ( StaleDeployment ) {
			self::stage_outcome( DeploymentOutcome::CODE_STALE_EVENT );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure( 'branch head verification failed', $failure, $log_context + array( 'step' => 'verify_current_head' ) );
			$fail_provider( $failure );
		}
	}

	/** Map typed archive/validator exceptions and PreparedArchive's closed staging/cleanup failures to reserved outcomes. */
	public static function archive_failure_outcome( Throwable $failure ): string {
		if ( $failure instanceof TemporaryArchiveException ) {
			return match ( $failure->reason() ) {
				'allocation_failed'     => DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED,
				'cleanup_failed'        => DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED,
				'archive_size_exceeded' => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
				default                 => DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED,
			};
		}
		if ( $failure instanceof ReasonedFailure ) {
			return match ( $failure->reason ) {
				FailureReason::CLEANUP_ALSO_FAILED->value  => DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED,
				FailureReason::ARCHIVE_PREPARE_FAILED->value => DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED,
				default                                    => self::VALIDATOR_OUTCOMES[ $failure->getCode() ] ?? DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED,
			};
		}
		if ( ! $failure instanceof RuntimeException ) {
			return DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
		}
		if ( isset( self::VALIDATOR_OUTCOMES[ $failure->getCode() ] ) ) {
			return self::VALIDATOR_OUTCOMES[ $failure->getCode() ];
		}
		$message = $failure->getMessage();
		if ( in_array( $message, self::PREPARED_ARCHIVE_CLEANUP_MESSAGES, true ) ) {
			return DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED;
		}
		if ( in_array( $message, self::PREPARED_ARCHIVE_TEMP_FILE_MESSAGES, true ) ) {
			return DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED;
		}

		return DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
	}

	/** Return null if the effective authorization cannot be determined safely. */
	private static function archive_authorization( #[\SensitiveParameter] mixed $headers ): ?bool {
		$raw = is_string( $headers );
		if ( $raw ) {
			// WordPress accepts raw fields and unfolds continuation lines before transport.
			$lines   = str_replace( "\r\n", "\n", $headers );
			$headers = explode( "\n", str_replace( array( "\n ", "\n\t" ), ' ', $lines ) );
		}
		if ( ! is_array( $headers ) ) {
			return null;
		}
		$authenticated = false;
		foreach ( $headers as $name => $value ) {
			if ( $raw ) {
				if ( '' === $value ) {
					continue;
				}
				list( $name, $value ) = array_pad( explode( ':', $value, 2 ), 2, null );
			}
			if ( ! is_string( $name ) || 1 !== preg_match( "/\A[!#$%&'*+.^_`|~a-zA-Z0-9-]+\z/", $name ) || ! is_scalar( $value ) || false !== strpbrk( (string) $value, "\r\n" ) ) {
				return null;
			}
			if ( 0 === strcasecmp( $name, 'Authorization' ) || 0 === strcasecmp( $name, 'Private-Token' ) ) {
				if ( $authenticated || ! is_string( $value ) || '' === trim( $value ) ) {
					return null;
				}
				$authenticated = true;
			}
		}

		return $authenticated;
	}

	/**
	 * @param array<string, mixed>       $log_context
	 * @param callable(?string): void    $cleanup_provider_archive
	 * @param callable(Throwable): never $fail_provider
	 */
	private static function download_provider_archive( ProviderPreparedArchive $archive, RepositoryReference $repository, string $destination, int $maximum_artifact_bytes, string $resolved_ref, array $log_context, callable $cleanup_provider_archive, callable $fail_provider ): void {
		$retry_outcome  = null;
		$failed_outcome = null;
		$initial_hop    = true;
		// A nested request from a WordPress HTTP filter runs one or more hooks deeper.
		$hook_depth     = count( $GLOBALS['wp_current_filter'] ?? array() ) + 1;
		$owns_call      = static fn (): bool => count( $GLOBALS['wp_current_filter'] ?? array() ) === $hook_depth;
		$call_token     = new \stdClass();
		$stream_matches = static fn ( #[\SensitiveParameter] array $args ): bool => ( $args['ran_booster_stream'] ?? null ) === $call_token
			&& true === ( $args['stream'] ?? null ) && ( $args['filename'] ?? null ) === $destination && 0 === ( $args['redirection'] ?? null )
			&& true === ( $args['reject_unsafe_urls'] ?? null ) && ( $args['limit_response_size'] ?? null ) === $maximum_artifact_bytes + 1;
		try {
			$authorize_retry = $archive instanceof AuthenticatedPreparedArchive ? $archive->reserve_download_retry( static fn ( #[\SensitiveParameter] array $args ): bool => $owns_call() && $stream_matches( $args ) ) : null;
			$url             = $archive->get_url();
			self::assert_safe_https_url( $url );
			$redirects = 0;
			for ( $attempt = 1; $attempt <= self::DOWNLOAD_ATTEMPTS; ++$attempt ) {
				while ( true ) {
					$authenticated = false;
					$guard         = static function ( mixed $preempt, #[\SensitiveParameter] array $arguments, string $request_url ) use ( $url, $owns_call, $stream_matches, &$authenticated, $retry_outcome, $initial_hop, $authorize_retry ): mixed {
						if ( ! $owns_call() ) {
							return $preempt;
						}
						if ( $request_url !== $url || ! $stream_matches( $arguments ) ) {
							self::stage_outcome( $retry_outcome ?? DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
						}
						$authenticated = self::archive_authorization( $arguments['headers'] ?? array() );
						if ( null === $authenticated || ( ! $initial_hop && $authenticated ) ) {
							self::stage_outcome( $retry_outcome ?? DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
						}
						if ( null !== $retry_outcome && null !== $authorize_retry && ! $authenticated ) {
							self::stage_outcome( $retry_outcome );
						}
						return $preempt;
					};
					try {
						if ( null !== $retry_outcome && null !== $authorize_retry ) {
							$authorize_retry( $url, $resolved_ref );
						}
						add_filter( 'pre_http_request', $guard, PHP_INT_MAX, 3 );
						$response = wp_safe_remote_get(
							$url,
							array(
								'ran_booster_stream'  => $call_token,
								'timeout'             => self::DOWNLOAD_TIMEOUT,
								'redirection'         => 0,
								'reject_unsafe_urls'  => true,
								'stream'              => true,
								'filename'            => $destination,
								'limit_response_size' => $maximum_artifact_bytes + 1,
							)
						);
					} catch ( AdmittedBranchStageFailure $failure ) {
						throw $failure;
					} catch ( Throwable $failure ) {
						if ( null === $retry_outcome ) {
							throw $failure;
						}
						self::stage_outcome( $retry_outcome );
					} finally {
						remove_filter( 'pre_http_request', $guard, PHP_INT_MAX );
						unset( $guard );
					}
					$status = (int) wp_remote_retrieve_response_code( $response );
					if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
						break;
					}
					// The redirect status itself then settles as the closed provider failure below.
					if ( self::ARCHIVE_REDIRECT_LIMIT <= $redirects ) {
						BoosterLogger::log(
							'branch archive redirect refused',
							$log_context + array(
								'step'        => 'prepare_archive',
								'event'       => 'archive_redirect_limit',
								'reason'      => 'redirect_blocked',
								'http_status' => (string) $status,
							)
						);
						break;
					}
					++$redirects;
					$location = wp_remote_retrieve_header( $response, 'location' );
					if ( ! is_string( $location ) ) {
						self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
					}
					self::assert_safe_https_url( $location );
					$url             = $location;
					$initial_hop     = false;
					$authorize_retry = null;
					$retry_outcome   = null;
				}

				if ( is_wp_error( $response ) ) {
					BoosterLogger::log_wp_http_error(
						'branch archive download failed',
						$response,
						$log_context + array(
							'step'         => 'prepare_archive',
							'outcome_code' => DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED,
						)
					);
					self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED );
				}
				$status             = (int) wp_remote_retrieve_response_code( $response );
				$retry_after_values = self::response_header_values( $response, 'retry-after' );
				$remaining_values   = self::response_header_values( $response, 'x-ratelimit-remaining' );
				// A rate limit on the archive request arrives as 403 with an exhausted quota or a Retry-After header.
				if ( 403 === $status && ( array() !== $retry_after_values || 0 === self::bounded_header_int( $remaining_values, 0, 0 ) ) ) {
					self::fail_archive_rate_limit( $status, $response, $retry_after_values, $log_context, $fail_provider );
				}
				$fail_http = static function ( int $http_status ) use ( $log_context ): never {
					$http_failure = new RuntimeException( '', $http_status );
					if ( ! in_array( $http_status, array( 301, 302, 303, 307, 308 ), true ) ) {
						BoosterLogger::log_provider_failure( 'branch archive download failed', $http_failure, $log_context + array( 'step' => 'prepare_archive' ) );
					}
					self::stage_outcome( DeploymentOutcome::from_provider_failure( $http_failure )->get_code() );
				};
				if ( 429 === $status || in_array( $status, array( 502, 503, 504 ), true ) ) {
					$short_retry = self::bounded_header_int( $retry_after_values, self::RETRY_AFTER_CAP, 0 );
					$can_retry   = $attempt < self::DOWNLOAD_ATTEMPTS && null !== $short_retry
						&& ! ( $initial_hop && null === $authorize_retry && ( $authenticated || $repository->private || null !== $repository->credential_id ) );
					// One retry, only after a numeric Retry-After no longer than the cap; any other answer is not waited for.
					if ( $can_retry ) {
						$retry_outcome = DeploymentOutcome::from_provider_failure( new RuntimeException( '', $status ) )->get_code();
						sleep( $short_retry );
						continue;
					}
					if ( 429 === $status ) {
						self::fail_archive_rate_limit( $status, $response, $retry_after_values, $log_context, $fail_provider );
					}
					$fail_http( $status );
				}
				if ( $status < 200 || $status >= 300 ) {
					$fail_http( $status );
				}
				// The size limit truncates a longer response silently, so a file past the limit is over-size, not corrupt.
				clearstatcache( true, $destination );
				if ( filesize( $destination ) > $maximum_artifact_bytes ) {
					self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE );
				}
				return;
			}
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AdmittedBranchStageFailure ) {
				$failed_outcome = $failure->outcome_code;
			}
			throw $failure;
		} finally {
			$cleanup_provider_archive( $failed_outcome );
		}
	}

	/**
	 * Attach bounded rate-limit delay/reset facts from an archive download response and fail through the provider path (#853).
	 *
	 * @param array<string, mixed>       $response
	 * @param list<string>               $retry_after_values
	 * @param array<string, mixed>       $log_context
	 * @param callable(Throwable): never $fail_provider
	 */
	private static function fail_archive_rate_limit( int $status, array $response, array $retry_after_values, array $log_context, callable $fail_provider ): never {
		$delay        = self::bounded_header_int( $retry_after_values, 86400, 1 );
		$header_reset = self::bounded_header_int( self::response_header_values( $response, 'x-ratelimit-reset' ), PHP_INT_MAX, 1 );
		$date_reset   = null === $delay ? self::header_http_date_timestamp( $retry_after_values ) : null;
		$now          = time();
		$reset_usable = static fn ( ?int $timestamp ): bool => null !== $timestamp && $timestamp > $now && $timestamp <= $now + 86400;
		$reset_at     = match ( true ) {
			null === $header_reset         => $date_reset,
			null === $date_reset           => $header_reset,
			$reset_usable( $header_reset ) => $header_reset,
			$reset_usable( $date_reset )   => $date_reset,
			default                        => max( $header_reset, $date_reset ),
		};
		$failure = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', http_status: $status, retry_after: $delay, reset_at: $reset_at ) );
		BoosterLogger::log_provider_failure( 'branch archive download rate limited', $failure, $log_context + array( 'step' => 'prepare_archive' ) );
		$fail_provider( $failure );
	}

	/**
	 * Read all trimmed non-empty raw header values, preferring Requests::getValues() so duplicate
	 * headers (including RFC 9110 HTTP-dates containing commas) are preserved without loss.
	 *
	 * @param array<string, mixed> $response
	 * @return list<string>
	 */
	private static function response_header_values( array $response, string $name ): array {
		$headers = $response['headers'] ?? null;
		$raw     = is_object( $headers ) && is_callable( array( $headers, 'getValues' ) )
			? $headers->getValues( $name )
			: null;
		if ( null === $raw ) {
			$raw = wp_remote_retrieve_header( $response, $name );
		}
		$values = array();
		foreach ( is_array( $raw ) ? $raw : array( $raw ) as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) ) {
				continue;
			}
			$trimmed = trim( (string) $item );
			if ( '' !== $trimmed ) {
				$values[] = $trimmed;
			}
		}

		return $values;
	}

	/**
	 * Parse a numeric header across raw or comma-joined duplicate values, normalizing leading zeros.
	 *
	 * @param list<string> $values
	 */
	private static function bounded_header_int( array $values, int $maximum, int $minimum = 1 ): ?int {
		$parsed = null;
		foreach ( $values as $value ) {
			foreach ( explode( ',', $value ) as $part ) {
				$token = trim( $part );
				if ( '' === $token || 1 !== preg_match( '/\A[0-9]+\z/', $token ) ) {
					return null;
				}
				$normalized = ltrim( $token, '0' );
				$normalized = '' === $normalized ? '0' : $normalized;
				$number     = filter_var(
					$normalized,
					FILTER_VALIDATE_INT,
					array(
						'options' => array(
							'min_range' => $minimum,
							'max_range' => $maximum,
						),
					)
				);
				if ( false === $number ) {
					return null;
				}
				$parsed = null === $parsed ? $number : max( $parsed, $number );
			}
		}

		return $parsed;
	}

	/**
	 * Parse RFC 9110 IMF-fixdate Retry-After values without splitting the weekday comma.
	 *
	 * @param list<string> $values
	 */
	private static function header_http_date_timestamp( array $values ): ?int {
		$parsed_timestamp = null;
		foreach ( $values as $value ) {
			$parts = preg_split( '/(?<=GMT),\s*/', $value );
			if ( ! is_array( $parts ) ) {
				return null;
			}
			foreach ( $parts as $part ) {
				$candidate = trim( $part );
				$parsed    = \DateTimeImmutable::createFromFormat( '!D, d M Y H:i:s \G\M\T', $candidate, new \DateTimeZone( 'GMT' ) );
				if ( ! $parsed instanceof \DateTimeImmutable || $parsed->format( 'D, d M Y H:i:s \G\M\T' ) !== $candidate || $parsed->getTimestamp() <= 0 ) {
					return null;
				}
				$timestamp        = $parsed->getTimestamp();
				$parsed_timestamp = null === $parsed_timestamp ? $timestamp : max( $parsed_timestamp, $timestamp );
			}
		}

		return $parsed_timestamp;
	}

	/** @param (callable(?string): void)|null $record_displacement */
	private static function cleanup_artifact_after_host_failure( PreparedArchive $artifact, ?string $displaced = null, ?callable $record_displacement = null ): void {
		try {
			$artifact->cleanup();
		} catch ( Throwable ) {
			if ( null !== $record_displacement ) {
				$record_displacement( $displaced );
			}
			self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
		}
	}

	private static function assert_safe_https_url( mixed $url ): void {
		if ( ! is_string( $url ) || '' === $url || trim( $url ) !== $url ) {
			self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Trust-boundary validation rejects malformed URLs using native parse_url semantics before admitting HTTPS artifacts.
		$parts = parse_url( $url );
		if ( false === filter_var( $url, FILTER_VALIDATE_URL ) || ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || '' === (string) ( $parts['host'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
		}
	}

	private static function archive_directory(): string {
		return rtrim( get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-booster-branch-updater';
	}

	/** @internal Throw a closed branch stage outcome for the admitted runner. */
	public static function stage_outcome( string $code, ?string $reason = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text preserves durable failure mapping; it is not output.
		throw new AdmittedBranchStageFailure( $code, $reason );
	}
}
