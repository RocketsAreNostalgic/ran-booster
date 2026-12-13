<?php
/**
 * Compatibility alias for the Core webhook state store.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\WebhookManagement;

/**
 * Compatibility alias for RAN\Webhook\WebhookStateStore retained for Admin webhook management callers.
 *
 * @internal Core webhook management persistence only.
 * @phpstan-import-type WebhookStateRecord from \RAN\Webhook\WebhookStateStore
 */
final class WebhookStateStore extends \RAN\Webhook\WebhookStateStore {
}
