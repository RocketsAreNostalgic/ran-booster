<?php

declare(strict_types=1);

namespace RAN\Storage;

/** Native opt-in for credential-usage counts, detail reads and reassignments. */
interface CredentialUsageConnection extends SqlReadConnection {

	public function get_var( string $query ): mixed;

	public function query( string $query ): mixed;
}
