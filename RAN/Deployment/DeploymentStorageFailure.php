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
		$message = self::can_translate() ? __( 'Booster could not safely store deployment state.', 'ran-booster' ) : 'Booster could not safely store deployment state.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message, 0, $previous );
	}

	public static function inconsistent(): self {
		$message = self::can_translate() ? __( 'Booster could not verify persisted deployment state.', 'ran-booster' ) : 'Booster could not verify persisted deployment state.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}

	/** Admission refused an install because Booster already manages the folder; the message is the generic one. */
	public static function folder_managed(): self {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( self::inconsistent()->getMessage(), self::FOLDER_MANAGED_CODE );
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
		$message = self::can_translate() ? __( 'Another Booster deployment is already running.', 'ran-booster' ) : 'Another Booster deployment is already running.';
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		$failure                 = new self( $message );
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
		$message = self::can_translate() ? __( 'Booster left a deployment attempt running.', 'ran-booster' ) : 'Booster left a deployment attempt running.';
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		$failure                 = new self( $message, self::LEFT_RUNNING_CODE );
		$failure->active_attempt = $active;

		return $failure;
	}

	public static function invalid_record(): self {
		$message = self::can_translate() ? __( 'Booster found an invalid deployment record.', 'ran-booster' ) : 'Booster found an invalid deployment record.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}

	public static function not_found(): self {
		$message = self::can_translate() ? __( 'The deployment attempt is no longer available.', 'ran-booster' ) : 'The deployment attempt is no longer available.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}

	public static function delivery_conflict(): self {
		$message = self::can_translate() ? __( 'The provider delivery ID was reused with different authenticated content.', 'ran-booster' ) : 'The provider delivery ID was reused with different authenticated content.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message, self::DELIVERY_CONFLICT_CODE );
	}

	/** Create a safe commit-failure exception while optionally retaining the internal cause chain. */
	public static function transaction_commit_failed( ?Throwable $previous = null ): self {
		$message = self::can_translate() ? __( 'Booster could not commit deployment state.', 'ran-booster' ) : 'Booster could not commit deployment state.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message, self::COMMIT_FAILURE_CODE, $previous );
	}

	public static function unsupported_database(): self {
		$message = self::can_translate() ? __( 'Booster deployment storage is unavailable because the database is unsupported.', 'ran-booster' ) : 'Booster deployment storage is unavailable because the database is unsupported.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message, self::DATABASE_UNSUPPORTED_CODE );
	}

	public static function capacity_exhausted(): self {
		$message = self::can_translate()
			? __( 'Booster deployment history is full. Resolve queued, running, or needs-attention deployments before retrying.', 'ran-booster' )
			: 'Booster deployment history is full. Resolve queued, running, or needs-attention deployments before retrying.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message, self::CAPACITY_EXHAUSTED_CODE );
	}

	private static function can_translate(): bool {
		return function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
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
