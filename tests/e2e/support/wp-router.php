<?php
/**
 * Loopback PHP built-in server router for Playwright E2E runs.
 *
 * Returns 204 for /favicon.ico to prevent spurious browser 404 console errors,
 * lets the built-in server serve existing static assets and PHP entrypoints
 * inside DOCUMENT_ROOT, and routes clean permalinks/REST URLs to index.php.
 *
 * @package RAN\Tests\E2E\Support
 */

declare(strict_types=1);

namespace RAN\Tests\E2E\Support;

// Loaded here, not with auto_prepend_file, which PHP's server would run twice for one request.
require_once dirname( __DIR__, 2 ) . '/Support/pinned-provider-dns.php';

return ( static function (): bool {
	if ( 'cli-server' !== PHP_SAPI ) {
		return false;
	}

	$server = filter_var_array( $_SERVER, FILTER_UNSAFE_RAW );
	if ( ! is_array( $server ) ) {
		$server = array();
	}
	$raw_uri      = $server['REQUEST_URI'] ?? null;
	$request_uri  = is_string( $raw_uri ) && '' !== $raw_uri ? $raw_uri : '/';
	$request_path = explode( '?', $request_uri, 2 )[0];
	$decoded_path = rawurldecode( $request_path );

	if ( '/favicon.ico' === $decoded_path ) {
		http_response_code( 204 );
		return true;
	}

	$raw_root      = $server['DOCUMENT_ROOT'] ?? null;
	$document_root = is_string( $raw_root ) && '' !== $raw_root ? realpath( $raw_root ) : false;
	if ( false === $document_root ) {
		return false;
	}

	if ( '/' !== $decoded_path && ! str_contains( $decoded_path, "\0" ) ) {
		$candidate = realpath( $document_root . $decoded_path );
		if ( false !== $candidate && str_starts_with( $candidate, $document_root . DIRECTORY_SEPARATOR ) ) {
			if ( is_file( $candidate ) ) {
				return false;
			}
			if ( is_dir( $candidate ) && is_file( $candidate . DIRECTORY_SEPARATOR . 'index.php' ) ) {
				return false;
			}
		}
	}

	$front_controller = $document_root . DIRECTORY_SEPARATOR . 'index.php';
	if ( ! is_file( $front_controller ) ) {
		return false;
	}

	require $front_controller;
	return true;
} )();
