<?php

declare(strict_types=0);

namespace RAN\Tests\AddOn;

use RAN\AddOn\Portability\PortabilityFacade;

/** Invokes report_failure() in default weak-type PHP mode (no strict_types=1). */
function call_report_failure_weakly( PortabilityFacade $facade, string $addon_slug, string $reason, mixed $error_code ): bool {
	return $facade->report_failure( $addon_slug, $reason, $error_code );
}
