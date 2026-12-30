<?php
/**
 * WordPress MU-plugin that routes provider HTTP requests to the local E2E stub,
 * fails closed on unhandled outbound HTTP, proves activation via a monotonic
 * heartbeat counter, and captures sanitized pre_wp_mail metadata.
 *
 * Configuration is supplied via wp-config.php constants or environment variables:
 * - RAN_E2E_STUB_URL: Loopback base URL for the local provider stub server.
 * - RAN_E2E_INTERCEPT_LOG: Path to JSONL log of intercepted and blocked calls.
 * - RAN_E2E_MAIL_LOG: Path to JSONL log of sanitized wp_mail metadata.
 * - RAN_E2E_HEARTBEAT_FILE: Path to monotonic MU-plugin boot counter file.
 *
 * @package RAN\Tests\E2E\Support
 */

declare(strict_types=1);

namespace RAN\Tests\E2E\Support;

use SplFileObject;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

( static function (): void {
	$read_config = static function ( string $name ): string {
		if ( defined( $name ) ) {
			$constant = constant( $name );
			if ( is_string( $constant ) && '' !== $constant ) {
				return $constant;
			}
		}
		$env = getenv( $name );
		return is_string( $env ) ? $env : '';
	};

	$append_jsonl = static function ( string $path, array $entry ): void {
		if ( '' === $path ) {
			return;
		}
		$encoded = wp_json_encode( $entry );
		if ( ! is_string( $encoded ) ) {
			return;
		}
		$file = new SplFileObject( $path, 'ab' );
		if ( $file->flock( LOCK_EX ) ) {
			try {
				$file->fwrite( $encoded . "\n" );
				$file->fflush();
			} finally {
				$file->flock( LOCK_UN );
			}
		}
	};

	$increment_heartbeat = static function ( string $path ): void {
		if ( '' === $path ) {
			return;
		}
		$file = new SplFileObject( $path, 'c+b' );
		if ( $file->flock( LOCK_EX ) ) {
			try {
				$raw   = '';
				$chunk = $file->fread( 64 );
				if ( is_string( $chunk ) ) {
					$raw = trim( $chunk );
				}
				$count = ctype_digit( $raw ) ? (int) $raw : 0;
				$file->ftruncate( 0 );
				$file->rewind();
				$file->fwrite( (string) ( $count + 1 ) . "\n" );
				$file->fflush();
			} finally {
				$file->flock( LOCK_UN );
			}
		}
	};

	$parse_url_parts = static function ( string $url ): array {
		if ( '' === $url ) {
			return array(
				'scheme' => '',
				'host'   => '',
				'port'   => 0,
				'path'   => '/',
				'query'  => '',
			);
		}
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) ) {
			return array(
				'scheme' => '',
				'host'   => '',
				'port'   => 0,
				'path'   => '/',
				'query'  => '',
			);
		}
		$scheme = is_string( $parsed['scheme'] ?? null ) ? strtolower( $parsed['scheme'] ) : '';
		$host   = is_string( $parsed['host'] ?? null ) ? strtolower( $parsed['host'] ) : '';
		$port   = is_int( $parsed['port'] ?? null )
			? $parsed['port']
			: ( 'https' === $scheme ? 443 : 80 );
		$path   = is_string( $parsed['path'] ?? null ) && '' !== $parsed['path'] ? $parsed['path'] : '/';
		$query  = is_string( $parsed['query'] ?? null ) ? $parsed['query'] : '';
		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'path'   => $path,
			'query'  => $query,
		);
	};

	$is_loopback_host = static fn ( string $host ): bool => in_array( $host, array( '127.0.0.1', 'localhost', '::1' ), true );

	$stub_url       = rtrim( $read_config( 'RAN_E2E_STUB_URL' ), '/' );
	$intercept_log  = $read_config( 'RAN_E2E_INTERCEPT_LOG' );
	$mail_log       = $read_config( 'RAN_E2E_MAIL_LOG' );
	$heartbeat_file = $read_config( 'RAN_E2E_HEARTBEAT_FILE' );

	// Prove positively on every WordPress boot that the fail-closed MU-plugin ran.
	$increment_heartbeat( $heartbeat_file );

	$stub_parts = $parse_url_parts( $stub_url );
	$stub_host  = $is_loopback_host( $stub_parts['host'] ) ? $stub_parts['host'] : '';
	$stub_port  = '' !== $stub_host ? $stub_parts['port'] : 0;

	$site_url   = (string) get_option( 'siteurl', '' );
	$site_parts = $parse_url_parts( $site_url );
	$site_host  = $is_loopback_host( $site_parts['host'] ) ? $site_parts['host'] : '';
	$site_port  = '' !== $site_host ? $site_parts['port'] : 0;

	$provider_hosts = array(
		'api.github.com',
		'github.com',
		'codeload.github.com',
		'objects.githubusercontent.com',
		'release-assets.githubusercontent.com',
		'api.bitbucket.org',
		'bitbucket.org',
	);

	add_filter(
		'http_request_host_is_external',
		static function ( bool $external, string $host, string $url ) use ( $stub_host, $stub_port, $parse_url_parts ): bool {
			if ( '' === $stub_host ) {
				return $external;
			}
			$parts = $parse_url_parts( $url );
			if ( strtolower( $host ) === $stub_host && $parts['port'] === $stub_port ) {
				return true;
			}
			return $external;
		},
		10,
		3
	);

	add_filter(
		'http_request_args',
		static function (
			array $parsed_args,
			string $url
		) use (
			$stub_host,
			$stub_port,
			$site_host,
			$site_port,
			$parse_url_parts
		): array {
			$parts      = $parse_url_parts( $url );
			$is_stub    = '' !== $stub_host && $stub_host === $parts['host'] && $stub_port === $parts['port'];
			$is_wp_site = '' !== $site_host && $site_host === $parts['host'] && $site_port === $parts['port'];
			if ( $is_stub || $is_wp_site ) {
				$parsed_args['redirection'] = 0;
			}
			return $parsed_args;
		},
		PHP_INT_MAX,
		2
	);

	add_filter(
		'pre_http_request',
		static function (
			mixed $pre,
			array $parsed_args,
			string $url
		) use (
			$stub_url,
			$stub_host,
			$stub_port,
			$site_host,
			$site_port,
			$provider_hosts,
			$intercept_log,
			$append_jsonl,
			$parse_url_parts
		): mixed {
			if ( false !== $pre ) {
				return $pre;
			}

			$parts  = $parse_url_parts( $url );
			$host   = $parts['host'];
			$port   = $parts['port'];
			$path   = $parts['path'];
			$query  = $parts['query'];
			$method = is_string( $parsed_args['method'] ?? null ) ? strtoupper( $parsed_args['method'] ) : 'GET';

			$headers         = is_array( $parsed_args['headers'] ?? null ) ? $parsed_args['headers'] : array();
			$has_auth_header = false;
			foreach ( $headers as $header_name => $header_value ) {
				if ( is_string( $header_name )
					&& in_array( strtolower( $header_name ), array( 'authorization', 'proxy-authorization', 'private-token' ), true )
					&& is_scalar( $header_value )
					&& '' !== trim( (string) $header_value ) ) {
					$has_auth_header = true;
					break;
				}
			}

			// Allow native transport strictly to the verified loopback stub or site endpoint with redirects disabled.
			$is_stub    = '' !== $stub_host && $stub_host === $host && $stub_port === $port;
			$is_wp_site = '' !== $site_host && $site_host === $host && $site_port === $port;
			if ( $is_stub || $is_wp_site ) {
				if ( 0 !== (int) ( $parsed_args['redirection'] ?? 0 ) ) {
					return new WP_Error(
						'ran_e2e_redirects_forbidden',
						'Redirects are disabled in E2E mode.'
					);
				}
				return false;
			}

			if ( in_array( $host, array( 'api.wordpress.org', 'wordpress.org', 'planet.wordpress.org' ), true ) ) {
				$append_jsonl(
					$intercept_log,
					array(
						'timestamp'       => time(),
						'kind'            => 'wp_org_stubbed',
						'method'          => $method,
						'host'            => $host,
						'has_auth_header' => false,
					)
				);
				$content_type = 'application/json; charset=utf-8';
				$body         = '{}';
				if ( 'api.wordpress.org' !== $host ) {
					$content_type = 'application/rss+xml; charset=utf-8';
					$body         = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel></channel></rss>';
				} elseif ( 1 === preg_match( '#\A/(plugins|themes)/update-check/1\.1/\z#', $path, $match ) ) {
					$encoded = wp_json_encode(
						array(
							$match[1]      => array(),
							'translations' => array(),
							'no_update'    => array(),
						)
					);
					$body    = is_string( $encoded ) ? $encoded : '{}';
				} elseif ( str_starts_with( $path, '/core/version-check/' ) ) {
					$encoded = wp_json_encode( array( 'offers' => array() ) );
					$body    = is_string( $encoded ) ? $encoded : '{}';
				}
				return array(
					'body'     => $body,
					'headers'  => array( 'content-type' => $content_type ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => $parsed_args['filename'] ?? null,
				);
			}

			if ( '' !== $stub_host && in_array( $host, $provider_hosts, true ) ) {
				$append_jsonl(
					$intercept_log,
					array(
						'timestamp'       => time(),
						'kind'            => 'intercepted',
						'method'          => $method,
						'host'            => $host,
						'has_auth_header' => $has_auth_header,
					)
				);
				$forward_url     = $stub_url . $path . ( '' !== $query ? '?' . $query : '' );
				$forward_args    = $parsed_args;
				$forward_headers = is_array( $forward_args['headers'] ?? null ) ? $forward_args['headers'] : array();
				foreach ( array_keys( $forward_headers ) as $header_name ) {
					if ( is_string( $header_name ) && 'x-ran-e2e-target-host' === strtolower( $header_name ) ) {
						unset( $forward_headers[ $header_name ] );
					}
				}
				$forward_headers['X-RAN-E2E-Target-Host'] = $host;
				$forward_args['headers']                  = $forward_headers;
				$forward_args['redirection']              = 0;
				$forward_args['reject_unsafe_urls']       = false;
				$forward_args['sslverify']                = false;
				return wp_remote_request( $forward_url, $forward_args );
			}

			$append_jsonl(
				$intercept_log,
				array(
					'timestamp'       => time(),
					'kind'            => 'blocked_outbound',
					'method'          => $method,
					'host'            => $host,
					'has_auth_header' => $has_auth_header,
				)
			);

			return new WP_Error(
				'ran_e2e_outbound_blocked',
				'Outbound HTTP is disabled during E2E tests.'
			);
		},
		PHP_INT_MIN,
		3
	);

	add_filter(
		'pre_wp_mail',
		static function ( mixed $pre, array $atts ) use ( $mail_log, $append_jsonl ): mixed {
			if ( null !== $pre ) {
				return $pre;
			}
			$to          = $atts['to'] ?? array();
			$to_count    = is_array( $to ) ? count( $to ) : ( is_string( $to ) && '' !== trim( $to ) ? 1 : 0 );
			$raw_subject = is_string( $atts['subject'] ?? null ) ? trim( $atts['subject'] ) : '';
			$message     = is_string( $atts['message'] ?? null ) ? $atts['message'] : '';
			$append_jsonl(
				$mail_log,
				array(
					'timestamp'                => time(),
					'to_count'                 => $to_count,
					'has_subject'              => '' !== $raw_subject,
					'subject_length'           => strlen( $raw_subject ),
					'is_booster_failure_email' => str_starts_with( $raw_subject, '[' ) && str_ends_with( $raw_subject, '] A RAN Booster update failed' ),
					'has_body'                 => '' !== trim( $message ),
					'body_length'              => strlen( $message ),
				)
			);
			return true;
		},
		10,
		2
	);

	// Opt-in public HTTPS callback origin for disposable webhook-management E2E tests.
	add_filter(
		'rest_url',
		static function ( string $url, string $path ): string {
			$origin = get_option( 'ran_e2e_webhook_public_origin', '' );
			if ( ! is_string( $origin ) || '' === $origin || ! str_starts_with( $origin, 'https://' ) ) {
				return $url;
			}
			$normalized_path = ltrim( $path, '/' );
			if ( ! str_starts_with( $normalized_path, 'ran-booster/v1/webhooks/' ) ) {
				return $url;
			}
			// Require exact ASCII https:// + RFC 1035/1123 DNS hostname (labels 1..63 chars,
			// total <= 253 chars) + optional single :port (1..65535) + optional single trailing /.
			$origin_pattern = '#\Ahttps://(?P<host>[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*)(?::(?P<port>[1-9][0-9]{0,4}))?/?\z#';
			if ( 1 !== preg_match( $origin_pattern, $origin, $matches ) ) {
				return $url;
			}
			$host = $matches['host'];
			if ( strlen( $host ) > 253 ) {
				return $url;
			}
			$port_raw = $matches['port'] ?? '';
			$port     = '' !== $port_raw ? (int) $port_raw : null;
			if ( null !== $port && ( $port < 1 || $port > 65535 ) ) {
				return $url;
			}
			$parsed = wp_parse_url( $origin );
			if ( ! is_array( $parsed ) ) {
				return $url;
			}
			$parsed_scheme = is_string( $parsed['scheme'] ?? null ) ? $parsed['scheme'] : '';
			$parsed_host   = is_string( $parsed['host'] ?? null ) ? $parsed['host'] : '';
			$parsed_port   = $parsed['port'] ?? null;
			$parsed_path   = $parsed['path'] ?? '';
			if ( 'https' !== $parsed_scheme || $parsed_host !== $host || $parsed_port !== $port
				|| array_key_exists( 'user', $parsed ) || array_key_exists( 'pass', $parsed )
				|| array_key_exists( 'query', $parsed ) || array_key_exists( 'fragment', $parsed )
				|| ! is_string( $parsed_path ) || ( '' !== $parsed_path && '/' !== $parsed_path ) ) {
				return $url;
			}
			$reconstructed = 'https://' . $host . ( null !== $port ? ':' . (string) $port : '' );
			return $reconstructed . '/wp-json/' . $normalized_path;
		},
		10,
		2
	);
} )();
