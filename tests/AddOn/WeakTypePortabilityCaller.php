<?php

declare(strict_types=0);

namespace RAN\Tests\AddOn;

use RAN\AddOn\Portability\PortabilityFacade;

/** Invokes report_failure() in default weak-type PHP mode (no strict_types=1). */
function call_report_failure_weakly( PortabilityFacade $facade, string $addon_slug, string $reason, mixed $error_code ): bool {
	return $facade->report_failure( $addon_slug, $reason, $error_code );
}

/** Invokes is_package_managed() in default weak-type PHP mode (no strict_types=1). */
function call_is_package_managed_weakly( PortabilityFacade $facade, mixed $type, mixed $identifier ): ?bool {
	return $facade->is_package_managed( $type, $identifier );
}

/**
 * Invokes available_credentials() in default weak-type PHP mode (no strict_types=1).
 *
 * @return list<array{id: string, label: string}>
 */
function call_available_credentials_weakly( PortabilityFacade $facade, mixed $provider_code ): array {
	return $facade->available_credentials( $provider_code );
}
