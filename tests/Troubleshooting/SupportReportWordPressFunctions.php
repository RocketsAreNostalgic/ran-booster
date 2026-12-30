<?php

declare(strict_types=1);

namespace RAN\Troubleshooting;

/**
 * @param array<string,string> $headers
 * @return array<string,string>
 */
function get_file_data( string $file, array $headers ): array {
	$GLOBALS['ran_booster_support_header_reads'][] = $file;
	if ( isset( $GLOBALS['ran_booster_support_header_failure'] ) ) {
		throw new \RuntimeException( '/private/header-canary; Authorization: private-token-canary' );
	}
	$result = array( 'Version' => $GLOBALS['ran_booster_support_version'] ?? '1.0.0-beta.41' );
	if ( isset( $headers['Name'] ) ) {
		$names          = $GLOBALS['ran_booster_support_plugin_names'] ?? array();
		$result['Name'] = is_array( $names ) && is_string( $names[ basename( $file ) ] ?? null )
			? $names[ basename( $file ) ]
			: ( is_string( $GLOBALS['ran_booster_support_plugin_name'] ?? null ) ? $GLOBALS['ran_booster_support_plugin_name'] : '' );
	}
	return $result;
}
