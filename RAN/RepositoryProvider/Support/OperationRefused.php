<?php
/**
 * Typed exception raised when a provider operation guard refuses execution.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use RuntimeException;

/**
 * Signals that Core's fresh operation_allowed guard refused a provider operation.
 */
final class OperationRefused extends RuntimeException {
}
