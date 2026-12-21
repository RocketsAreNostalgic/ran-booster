<?php
/**
 * Safe fail-closed persistence boundary exception for deployment storage.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use RuntimeException;
use Throwable;

/**
 * A fail-closed persistence boundary. Its message is intentionally safe to
 * show to an administrator and never includes database diagnostic text.
 */
final class DeploymentStorageFailure extends RuntimeException {
	private const COMMIT_FAILURE_CODE       = 1;
	private const DELIVERY_CONFLICT_CODE    = 2;
	private const DATABASE_UNSUPPORTED_CODE = 3;
	private const CAPACITY_EXHAUSTED_CODE   = 4;
	private const LEFT_RUNNING_CODE         = 5;
	private const FOLDER_MANAGED_CODE       = 6;

	/** @var array<string, bool|int|string|null>|null */
	private ?array $active_attempt = null;

	/** Create a safe storage-unavailable failure while optionally retaining the internal cause chain. */
	public static function unavailable( ?Throwable $previous = null ): self {
		return self::from_diagnostic( 'ran_booster_deployment_storage_unavailable', 0, $previous );
	}

	public static function inconsistent(): self {
		return self::from_diagnostic( 'ran_booster_deployment_storage_inconsistent' );
	}

	/** Admission refused an install because Booster already manages the folder; the message is the generic one. */
	public static function folder_managed(): self {
		return self::from_diagnostic( 'ran_booster_deployment_storage_inconsistent', self::FOLDER_MANAGED_CODE );
	}

	/** @param array<string, bool|int|string|null> $active_attempt */
	public static function contention( array $active_attempt ): self {
		if ( ! is_int( $active_attempt['id'] ?? null )
			|| $active_attempt['id'] < 1
			|| ! is_string( $active_attempt['correlation_id'] ?? null )
			|| preg_match( '/^[a-f0-9]{32}$/D', $active_attempt['correlation_id'] ) !== 1
			|| ! is_string( $active_attempt['state'] ?? null )
			|| ! in_array( $active_attempt['state'], array( 'queued', 'running', 'needs_attention' ), true )
			|| ! is_string( $active_attempt['package_type'] ?? null )
			|| ! in_array( $active_attempt['package_type'], array( 'plugin', 'theme' ), true )
			|| ! is_string( $active_attempt['package_slug'] ?? null )
		) {
			return self::inconsistent();
		}
		$failure                 = self::from_diagnostic( 'ran_booster_deployment_already_running' );
		$failure->active_attempt = array_intersect_key(
			$active_attempt,
			array_flip( array( 'id', 'correlation_id', 'state', 'package_type', 'package_slug' ) )
		);

		return $failure;
	}

	/** @param array<string, bool|int|string|null> $attempt */
	public static function left_running( array $attempt ): self {
		$active = self::contention( $attempt )->active_attempt;
		if ( null === $active ) {
			return self::inconsistent();
		}
		$failure                 = self::from_diagnostic( 'ran_booster_deployment_left_running', self::LEFT_RUNNING_CODE );
		$failure->active_attempt = $active;

		return $failure;
	}

	public static function invalid_record(): self {
		return self::from_diagnostic( 'ran_booster_deployment_invalid_record' );
	}

	public static function not_found(): self {
		return self::from_diagnostic( 'ran_booster_deployment_not_found' );
	}

	public static function delivery_conflict(): self {
		return self::from_diagnostic( 'ran_booster_deployment_delivery_conflict', self::DELIVERY_CONFLICT_CODE );
	}

	/** Create a safe commit-failure exception while optionally retaining the internal cause chain. */
	public static function transaction_commit_failed( ?Throwable $previous = null ): self {
		return self::from_diagnostic( 'ran_booster_deployment_commit_failed', self::COMMIT_FAILURE_CODE, $previous );
	}

	public static function unsupported_database(): self {
		return self::from_diagnostic( 'ran_booster_deployment_database_unsupported', self::DATABASE_UNSUPPORTED_CODE );
	}

	public static function capacity_exhausted(): self {
		return self::from_diagnostic( 'ran_booster_deployment_capacity_exhausted', self::CAPACITY_EXHAUSTED_CODE );
	}

	private static function from_diagnostic( string $diagnostic_id, int $code = 0, ?Throwable $previous = null ): self {
		$message = function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 )
			? match ( $diagnostic_id ) {
				'ran_booster_deployment_storage_unavailable'  => __( 'Booster could not safely store deployment state.', 'ran-booster' ),
				'ran_booster_deployment_storage_inconsistent' => __( 'Booster could not verify persisted deployment state.', 'ran-booster' ),
				'ran_booster_deployment_already_running'      => __( 'Another Booster deployment is already running.', 'ran-booster' ),
				'ran_booster_deployment_left_running'         => __( 'Booster left a deployment attempt running.', 'ran-booster' ),
				'ran_booster_deployment_invalid_record'       => __( 'Booster found an invalid deployment record.', 'ran-booster' ),
				'ran_booster_deployment_not_found'            => __( 'The deployment attempt is no longer available.', 'ran-booster' ),
				'ran_booster_deployment_delivery_conflict'    => __( 'The provider delivery ID was reused with different authenticated content.', 'ran-booster' ),
				'ran_booster_deployment_commit_failed'        => __( 'Booster could not commit deployment state.', 'ran-booster' ),
				'ran_booster_deployment_database_unsupported' => __( 'Booster deployment storage is unavailable because the database is unsupported.', 'ran-booster' ),
				default                                       => __( 'Booster deployment history is full. Resolve queued, running, or needs-attention deployments before retrying.', 'ran-booster' ),
			}
			: $diagnostic_id;

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message, $code, $previous );
	}

	/** Whether the failure occurred during or after COMMIT so durable admission is uncertain. */
	public function is_commit_failure(): bool {
		return self::COMMIT_FAILURE_CODE === $this->getCode();
	}

	public function is_delivery_conflict(): bool {
		return self::DELIVERY_CONFLICT_CODE === $this->getCode();
	}

	public function is_database_unsupported(): bool {
		return self::DATABASE_UNSUPPORTED_CODE === $this->getCode();
	}

	public function is_left_running(): bool {
		return self::LEFT_RUNNING_CODE === $this->getCode();
	}

	public function is_capacity_exhausted(): bool {
		return self::CAPACITY_EXHAUSTED_CODE === $this->getCode();
	}

	public function is_folder_managed(): bool {
		return self::FOLDER_MANAGED_CODE === $this->getCode();
	}

	public function get_active_correlation_id(): ?string {
		$correlation_id = $this->active_attempt['correlation_id'] ?? null;

		return is_string( $correlation_id ) ? $correlation_id : null;
	}

	/** @return array<string, bool|int|string|null>|null */
	public function get_active_attempt(): ?array {
		return $this->active_attempt;
	}
}
