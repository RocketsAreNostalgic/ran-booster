<?php
/**
 * Deterministic loopback HTTP provider stub for Playwright E2E journeys.
 *
 * Serves GitHub JSON metadata (including `/user` credential validation) and
 * release/branch ZIP fixtures described by the manifest file at
 * RAN_E2E_STUB_MANIFEST. Archive endpoints emit realistic cross-host `302 Found`
 * redirects (`api.github.com` -> `release-assets.githubusercontent.com` for
 * release assets and `codeload.github.com` for branch zipballs), and the
 * redirected download routes fail closed (`403`) if any credential header
 * (`Authorization`, `Proxy-Authorization`, `Private-Token`) is forwarded.
 * Appends strictly sanitized request metadata (timestamp, method, allowlisted
 * provider host, allowlisted endpoint, allowlisted manifest fixture identifier,
 * has_auth_header boolean, status) to RAN_E2E_STUB_LOG. Never records raw paths,
 * query strings, tokens, secrets, cookies, or Authorization header values.
 *
 * @package RAN\Tests\E2E\Support
 */

declare(strict_types=1);

namespace RAN\Tests\E2E\Support;

use JsonException;
use SplFileObject;

return ( static function (): bool {
	if ( 'cli-server' !== PHP_SAPI ) {
		return false;
	}

	$read_text = static function ( string $path ): ?string {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$file    = new SplFileObject( $path, 'rb' );
		$content = '';
		while ( ! $file->eof() ) {
			$chunk = $file->fread( 65536 );
			if ( false === $chunk ) {
				break;
			}
			$content .= $chunk;
		}
		return $content;
	};

	$write_body = static function ( string $body ): void {
		$stream = new SplFileObject( 'php://output', 'wb' );
		$stream->fwrite( $body );
	};

	$stream_file = static function ( string $path ): void {
		$source = new SplFileObject( $path, 'rb' );
		$target = new SplFileObject( 'php://output', 'wb' );
		while ( ! $source->eof() ) {
			$chunk = $source->fread( 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$target->fwrite( $chunk );
		}
	};

	$encode_json = static function ( mixed $value ): string {
		$encoder = 'json_encode';
		$encoded = $encoder( $value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		return is_string( $encoded ) ? $encoded : '{}';
	};

	$server = filter_var_array( $_SERVER, FILTER_UNSAFE_RAW );
	if ( ! is_array( $server ) ) {
		$server = array();
	}
	$raw_method = $server['REQUEST_METHOD'] ?? null;
	$method     = is_string( $raw_method ) && '' !== $raw_method ? strtoupper( $raw_method ) : 'GET';
	$raw_uri    = $server['REQUEST_URI'] ?? null;
	$uri        = is_string( $raw_uri ) && '' !== $raw_uri ? $raw_uri : '/';
	$uri_parts  = explode( '?', $uri, 2 );
	$path       = $uri_parts[0];
	$query_str  = $uri_parts[1] ?? '';
	$query      = array();
	if ( '' !== $query_str ) {
		parse_str( $query_str, $query );
	}
	$allowed_hosts   = array( 'api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com', 'api.bitbucket.org', 'bitbucket.org' );
	$raw_target_host = $server['HTTP_X_RAN_E2E_TARGET_HOST'] ?? null;
	$normalized_host = is_string( $raw_target_host ) ? strtolower( trim( $raw_target_host ) ) : '';
	$target_host     = in_array( $normalized_host, $allowed_hosts, true ) ? $normalized_host : '';

	$has_auth_header = false;
	foreach ( array( 'HTTP_AUTHORIZATION', 'HTTP_PROXY_AUTHORIZATION', 'HTTP_PRIVATE_TOKEN' ) as $auth_key ) {
		$raw_auth = $server[ $auth_key ] ?? null;
		if ( is_string( $raw_auth ) && '' !== trim( $raw_auth ) ) {
			$has_auth_header = true;
			break;
		}
	}

	$append_log = static function ( int $status, string $endpoint, string $fixture = '' ) use ( $method, $target_host, $has_auth_header, $encode_json ): void {
		$log_path = getenv( 'RAN_E2E_STUB_LOG' );
		if ( ! is_string( $log_path ) || '' === $log_path ) {
			return;
		}
		$entry = array(
			'timestamp'       => time(),
			'method'          => $method,
			'host'            => $target_host,
			'endpoint'        => $endpoint,
			'fixture'         => $fixture,
			'has_auth_header' => $has_auth_header,
			'status'          => $status,
		);
		$file  = new SplFileObject( $log_path, 'ab' );
		if ( $file->flock( LOCK_EX ) ) {
			try {
				$file->fwrite( $encode_json( $entry ) . "\n" );
				$file->fflush();
			} finally {
				$file->flock( LOCK_UN );
			}
		}
	};

	$send_json = static function ( int $status, mixed $payload, string $endpoint, string $fixture = '' ) use ( $append_log, $write_body, $encode_json ): bool {
		http_response_code( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		$append_log( $status, $endpoint, $fixture );
		$write_body( $encode_json( $payload ) );
		return true;
	};

	$send_text = static function ( int $status, string $payload, string $endpoint, string $fixture = '' ) use ( $append_log, $write_body ): bool {
		http_response_code( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		$append_log( $status, $endpoint, $fixture );
		$write_body( $payload );
		return true;
	};

	$send_no_content = static function ( string $endpoint, string $fixture = '' ) use ( $append_log ): bool {
		http_response_code( 204 );
		$append_log( 204, $endpoint, $fixture );
		return true;
	};

	$read_request_body = static function (): string {
		$stream  = new SplFileObject( 'php://input', 'rb' );
		$content = '';
		while ( ! $stream->eof() ) {
			$chunk = $stream->fread( 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$content .= $chunk;
		}
		return $content;
	};

	$send_redirect = static function ( string $location, string $endpoint, string $fixture = '' ) use ( $append_log ): bool {
		http_response_code( 302 );
		header( 'Location: ' . $location );
		header( 'Content-Length: 0' );
		$append_log( 302, $endpoint, $fixture );
		return true;
	};

	$send_binary = static function ( string $file_path, string $content_type, string $endpoint, string $fixture = '' ) use ( $append_log, $stream_file, $send_json ): bool {
		if ( '' === $file_path || ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			return $send_json( 404, array( 'message' => 'Not Found' ), 'asset_missing', $fixture );
		}
		$size = filesize( $file_path );
		http_response_code( 200 );
		header( 'Content-Type: ' . $content_type );
		if ( false !== $size ) {
			header( 'Content-Length: ' . (string) $size );
		}
		$append_log( 200, $endpoint, $fixture );
		$stream_file( $file_path );
		return true;
	};

	$serve_redirected_archive = static function ( string $file_path, string $content_type, string $endpoint, string $fixture, array $expected_hosts ) use ( $target_host, $has_auth_header, $send_json, $send_binary ): bool {
		if ( '' !== $target_host && ! in_array( $target_host, $expected_hosts, true ) ) {
			return $send_json( 400, array( 'message' => 'Redirected archive download reached unexpected host' ), $endpoint . '_wrong_host', $fixture );
		}
		if ( $has_auth_header ) {
			return $send_json( 403, array( 'message' => 'Authorization header must not be forwarded to redirected download host' ), $endpoint . '_auth_leaked', $fixture );
		}
		return $send_binary( $file_path, $content_type, $endpoint, $fixture );
	};

	$redirect_archive_or_404 = static function ( ?string $file_path, string $not_found_endpoint, string $location, string $endpoint, string $fixture ) use ( $send_json, $send_redirect ): bool {
		if ( null === $file_path ) {
			return $send_json( 404, array( 'message' => 'Not Found' ), $not_found_endpoint, $fixture );
		}
		if ( '' === $file_path || ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			return $send_json( 404, array( 'message' => 'Not Found' ), 'asset_missing', $fixture );
		}
		return $send_redirect( $location, $endpoint, $fixture );
	};

	if ( '/__e2e/ready' === $path ) {
		http_response_code( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		$write_body( '{"status":"ready"}' );
		return true;
	}

	$manifest_path = getenv( 'RAN_E2E_STUB_MANIFEST' );
	$manifest_raw  = is_string( $manifest_path ) ? $read_text( $manifest_path ) : null;
	$manifest      = array();
	if ( is_string( $manifest_raw ) && '' !== trim( $manifest_raw ) ) {
		try {
			$decoded = json_decode( $manifest_raw, true, 512, JSON_THROW_ON_ERROR );
			if ( is_array( $decoded ) ) {
				$manifest = $decoded;
			}
		} catch ( JsonException ) {
			return $send_json( 500, array( 'message' => 'Invalid stub manifest' ), 'manifest_error' );
		}
	}

	$raw_downloads = is_array( $manifest['raw_downloads'] ?? null ) ? $manifest['raw_downloads'] : array();
	if ( isset( $raw_downloads[ $path ] ) && is_string( $raw_downloads[ $path ] ) ) {
		return $send_binary( $raw_downloads[ $path ], 'application/zip', 'raw_download', basename( $raw_downloads[ $path ] ) );
	}

	if ( '/user' === $path ) {
		if ( ! $has_auth_header ) {
			return $send_json( 401, array( 'message' => 'Requires authentication' ), 'user_unauthenticated' );
		}
		$user = is_array( $manifest['user'] ?? null ) ? $manifest['user'] : null;
		if ( null === $user ) {
			return $send_json( 401, array( 'message' => 'Bad credentials' ), 'user_not_configured' );
		}
		$status     = is_int( $user['status'] ?? null ) ? $user['status'] : 200;
		$fixture_id = is_string( $user['fixture'] ?? null ) && '' !== $user['fixture'] ? $user['fixture'] : 'user';
		if ( is_string( $user['token_expiration'] ?? null ) && '' !== $user['token_expiration'] ) {
			header( 'github-authentication-token-expiration: ' . $user['token_expiration'] );
		}
		$payload = is_array( $user['payload'] ?? null )
			? $user['payload']
			: array(
				'login' => is_string( $user['login'] ?? null ) && '' !== $user['login'] ? $user['login'] : 'e2e-bot',
			);
		return $send_json( $status, $payload, 'user', $fixture_id );
	}

	$repositories = is_array( $manifest['repositories'] ?? null ) ? $manifest['repositories'] : array();

	$find_branch_by_sha_in = static function ( array $branches, string $ref ): ?array {
		foreach ( $branches as $candidate_branch ) {
			if ( is_array( $candidate_branch ) && is_string( $candidate_branch['sha'] ?? null ) && 0 === strcasecmp( $candidate_branch['sha'], $ref ) ) {
				return $candidate_branch;
			}
		}
		return null;
	};

	$find_branch_ref_in = static function ( array $branches, string $ref ) use ( $find_branch_by_sha_in ): ?array {
		return is_array( $branches[ $ref ] ?? null ) ? $branches[ $ref ] : $find_branch_by_sha_in( $branches, $ref );
	};

	$find_release_asset_path = static function ( array $repo_entry, int $asset_id ): ?string {
		$repo_releases = is_array( $repo_entry['releases'] ?? null ) ? $repo_entry['releases'] : array();
		foreach ( $repo_releases as $release ) {
			if ( ! is_array( $release ) || ! is_array( $release['assets'] ?? null ) ) {
				continue;
			}
			foreach ( $release['assets'] as $asset ) {
				if ( is_array( $asset ) && (int) ( $asset['id'] ?? 0 ) === $asset_id && is_string( $asset['file_path'] ?? null ) ) {
					return $asset['file_path'];
				}
			}
		}
		return null;
	};

	if ( 1 === preg_match( '#\A/github-production-release-asset/([^/]+)/([^/]+)/([0-9]+)\z#', $path, $asset_dl_match ) ) {
		$dl_full_name  = rawurldecode( $asset_dl_match[1] ) . '/' . rawurldecode( $asset_dl_match[2] );
		$dl_repo       = is_array( $repositories[ $dl_full_name ] ?? null ) ? $repositories[ $dl_full_name ] : null;
		$dl_fixture_id = null !== $dl_repo && is_string( $dl_repo['full_name'] ?? null ) ? $dl_repo['full_name'] : ( null !== $dl_repo ? $dl_full_name : '' );
		$asset_path    = null !== $dl_repo ? $find_release_asset_path( $dl_repo, (int) $asset_dl_match[3] ) : null;
		return null !== $asset_path
			? $serve_redirected_archive( $asset_path, 'application/octet-stream', 'release_asset_download', $dl_fixture_id, array( 'release-assets.githubusercontent.com', 'objects.githubusercontent.com' ) )
			: $send_json( 404, array( 'message' => 'Not Found' ), 'release_asset_download_not_found', $dl_fixture_id );
	}

	if ( 1 === preg_match( '#\A/([^/]+)/([^/]+)/legacy\.zip/(.+)\z#', $path, $zip_dl_match )
		&& ! in_array( rawurldecode( $zip_dl_match[1] ), array( 'repos', 'users', 'repositories', '__e2e' ), true ) ) {
		$dl_full_name  = rawurldecode( $zip_dl_match[1] ) . '/' . rawurldecode( $zip_dl_match[2] );
		$dl_repo       = is_array( $repositories[ $dl_full_name ] ?? null ) ? $repositories[ $dl_full_name ] : null;
		$dl_fixture_id = null !== $dl_repo && is_string( $dl_repo['full_name'] ?? null ) ? $dl_repo['full_name'] : ( null !== $dl_repo ? $dl_full_name : '' );
		$dl_branch     = null !== $dl_repo && is_array( $dl_repo['branches'] ?? null ) ? $find_branch_ref_in( $dl_repo['branches'], rawurldecode( $zip_dl_match[3] ) ) : null;
		$dl_zip_path   = is_array( $dl_branch ) && is_string( $dl_branch['zip_path'] ?? null ) ? $dl_branch['zip_path'] : null;
		return null !== $dl_zip_path
			? $serve_redirected_archive( $dl_zip_path, 'application/zip', 'zipball_download', $dl_fixture_id, array( 'codeload.github.com' ) )
			: $send_json( 404, array( 'message' => 'Not Found' ), 'zipball_download_not_found', $dl_fixture_id );
	}

	$public_repo_payload = static function ( array $repo ): array {
		$fields = array( 'id', 'name', 'full_name', 'private', 'default_branch', 'html_url', 'owner' );
		$result = array();
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $repo ) ) {
				$result[ $field ] = $repo[ $field ];
			}
		}
		return $result;
	};

	$public_release_payload = static function ( array $release ): array {
		$copy = $release;
		if ( is_array( $copy['assets'] ?? null ) ) {
			$clean_assets = array();
			foreach ( $copy['assets'] as $asset ) {
				if ( ! is_array( $asset ) ) {
					continue;
				}
				unset( $asset['file_path'] );
				$clean_assets[] = $asset;
			}
			$copy['assets'] = $clean_assets;
		}
		return $copy;
	};

	if ( 1 === preg_match( '#\A/users/([^/]+)\z#', $path, $user_match ) ) {
		$owner = rawurldecode( $user_match[1] );
		foreach ( $repositories as $repo ) {
			if ( is_array( $repo ) && 0 === strcasecmp( (string) ( $repo['owner']['login'] ?? '' ), $owner ) ) {
				return $send_json(
					200,
					array(
						'login' => (string) ( $repo['owner']['login'] ?? $owner ),
						'type'  => 'User',
					),
					'user_account',
					$owner
				);
			}
		}
		return $send_json( 404, array( 'message' => 'Not Found' ), 'user_account_not_found' );
	}

	if ( 1 === preg_match( '#\A/users/([^/]+)/repos\z#', $path, $user_repos_match ) ) {
		$owner = rawurldecode( $user_repos_match[1] );
		$page  = is_scalar( $query['page'] ?? null ) ? (int) $query['page'] : 1;
		if ( $page > 1 ) {
			return $send_json( 200, array(), 'user_repos_page', $owner );
		}
		$items = array();
		foreach ( $repositories as $repo ) {
			if ( is_array( $repo )
				&& empty( $repo['private'] )
				&& 0 === strcasecmp( (string) ( $repo['owner']['login'] ?? '' ), $owner ) ) {
				$items[] = $public_repo_payload( $repo );
			}
		}
		return $send_json( 200, $items, 'user_repos', $owner );
	}

	if ( 1 === preg_match( '#\A/repositories/([0-9]+)\z#', $path, $id_match ) ) {
		$target_id = (int) $id_match[1];
		foreach ( $repositories as $repo_key => $repo ) {
			if ( is_array( $repo ) && (int) ( $repo['id'] ?? 0 ) === $target_id ) {
				$fixture_id = is_string( $repo_key ) ? $repo_key : (string) $target_id;
				return $send_json( 200, $public_repo_payload( $repo ), 'repository_by_id', $fixture_id );
			}
		}
		return $send_json( 404, array( 'message' => 'Not Found' ), 'repository_by_id_not_found' );
	}

	if ( 1 !== preg_match( '#\A/repos/([^/]+)/([^/]+)(/.*)?\z#', $path, $repo_match ) ) {
		return $send_json( 404, array( 'message' => 'Not Found' ), 'route_not_found' );
	}

	$repo_owner = rawurldecode( $repo_match[1] );
	$repo_name  = rawurldecode( $repo_match[2] );
	$full_name  = $repo_owner . '/' . $repo_name;
	$sub_path   = $repo_match[3] ?? '';
	$repo       = is_array( $repositories[ $full_name ] ?? null ) ? $repositories[ $full_name ] : null;
	if ( null === $repo ) {
		return $send_json( 404, array( 'message' => 'Not Found' ), 'repository_not_found' );
	}

	$fixture_id = is_string( $repo['full_name'] ?? null ) ? $repo['full_name'] : $full_name;

	if ( '' === $sub_path || '/' === $sub_path ) {
		$delay_ms = is_int( $repo['delay_ms'] ?? null ) ? $repo['delay_ms'] : 0;
		if ( $delay_ms > 0 ) {
			usleep( min( $delay_ms, 10000 ) * 1000 );
		}
		return $send_json( 200, $public_repo_payload( $repo ), 'repository', $fixture_id );
	}

	$branches = is_array( $repo['branches'] ?? null ) ? $repo['branches'] : array();
	$releases = is_array( $repo['releases'] ?? null ) ? $repo['releases'] : array();

	$find_branch_by_sha = static fn ( string $ref ): ?array => $find_branch_by_sha_in( $branches, $ref );
	$find_branch_ref    = static fn ( string $ref ): ?array => $find_branch_ref_in( $branches, $ref );

	if ( '/branches' === $sub_path ) {
		$page = is_scalar( $query['page'] ?? null ) ? (int) $query['page'] : 1;
		if ( $page > 1 ) {
			return $send_json( 200, array(), 'branches_page', $fixture_id );
		}
		$items = array();
		foreach ( $branches as $branch_name => $branch_data ) {
			if ( ! is_string( $branch_name ) || ! is_array( $branch_data ) ) {
				continue;
			}
			$items[] = array(
				'name'   => $branch_name,
				'commit' => array(
					'sha' => is_string( $branch_data['sha'] ?? null ) ? $branch_data['sha'] : str_repeat( 'a', 40 ),
				),
			);
		}
		return $send_json( 200, $items, 'branches', $fixture_id );
	}

	if ( 1 === preg_match( '#\A/branches/(.+)\z#', $sub_path, $branch_match ) ) {
		$branch_name = rawurldecode( $branch_match[1] );
		$branch_data = is_array( $branches[ $branch_name ] ?? null ) ? $branches[ $branch_name ] : null;
		if ( null === $branch_data ) {
			return $send_json( 404, array( 'message' => 'Branch not found' ), 'branch_not_found', $fixture_id );
		}
		return $send_json(
			200,
			array(
				'name'   => $branch_name,
				'commit' => array(
					'sha' => is_string( $branch_data['sha'] ?? null ) ? $branch_data['sha'] : str_repeat( 'a', 40 ),
				),
			),
			'branch',
			$fixture_id
		);
	}

	if ( 1 === preg_match( '#\A/commits/(.+)\z#', $sub_path, $commit_match ) ) {
		$ref = rawurldecode( $commit_match[1] );
		if ( is_array( $branches[ $ref ] ?? null ) ) {
			$sha = is_string( $branches[ $ref ]['sha'] ?? null ) ? $branches[ $ref ]['sha'] : str_repeat( 'a', 40 );
			return $send_text( 200, $sha, 'commit_branch', $fixture_id );
		}
		$matched_branch = $find_branch_by_sha( $ref );
		if ( null !== $matched_branch ) {
			return $send_text( 200, $matched_branch['sha'], 'commit_sha', $fixture_id );
		}
		foreach ( $releases as $release ) {
			if ( is_array( $release ) && ( $release['tag_name'] ?? null ) === $ref ) {
				$sha = is_string( $release['commit_sha'] ?? null ) ? $release['commit_sha'] : str_repeat( 'b', 40 );
				return $send_text( 200, $sha, 'commit_tag', $fixture_id );
			}
		}
		return $send_json( 404, array( 'message' => 'No commit found for SHA' ), 'commit_not_found', $fixture_id );
	}

	if ( '/releases' === $sub_path ) {
		$page = is_scalar( $query['page'] ?? null ) ? (int) $query['page'] : 1;
		if ( $page > 1 ) {
			return $send_json( 200, array(), 'releases_page', $fixture_id );
		}
		$payload = array();
		foreach ( $releases as $release ) {
			if ( is_array( $release ) ) {
				$payload[] = $public_release_payload( $release );
			}
		}
		return $send_json( 200, $payload, 'releases', $fixture_id );
	}

	if ( 1 === preg_match( '#\A/releases/tags/(.+)\z#', $sub_path, $tag_match ) ) {
		$tag = rawurldecode( $tag_match[1] );
		foreach ( $releases as $release ) {
			if ( is_array( $release ) && ( $release['tag_name'] ?? null ) === $tag ) {
				return $send_json( 200, $public_release_payload( $release ), 'release_by_tag', $fixture_id );
			}
		}
		return $send_json( 404, array( 'message' => 'Not Found' ), 'release_tag_not_found', $fixture_id );
	}

	if ( 1 === preg_match( '#\A/releases/([0-9]+)\z#', $sub_path, $rel_match ) ) {
		$release_id = (int) $rel_match[1];
		foreach ( $releases as $release ) {
			if ( is_array( $release ) && (int) ( $release['id'] ?? 0 ) === $release_id ) {
				return $send_json( 200, $public_release_payload( $release ), 'release_by_id', $fixture_id );
			}
		}
		return $send_json( 404, array( 'message' => 'Not Found' ), 'release_id_not_found', $fixture_id );
	}

	if ( 1 === preg_match( '#\A/releases/assets/([0-9]+)\z#', $sub_path, $asset_match ) ) {
		$asset_id = (int) $asset_match[1];
		$location = 'https://release-assets.githubusercontent.com/github-production-release-asset/' . rawurlencode( $repo_owner ) . '/' . rawurlencode( $repo_name ) . '/' . (string) $asset_id;
		return $redirect_archive_or_404( $find_release_asset_path( $repo, $asset_id ), 'release_asset_not_found', $location, 'release_asset', $fixture_id );
	}

	if ( 1 === preg_match( '#\A/zipball/(.+)\z#', $sub_path, $zip_match ) ) {
		$zip_ref     = rawurldecode( $zip_match[1] );
		$branch_data = $find_branch_ref( $zip_ref );
		$zip_path    = null !== $branch_data && is_string( $branch_data['zip_path'] ?? null ) ? $branch_data['zip_path'] : null;
		$location    = 'https://codeload.github.com/' . rawurlencode( $repo_owner ) . '/' . rawurlencode( $repo_name ) . '/legacy.zip/' . rawurlencode( $zip_ref );
		return $redirect_archive_or_404( $zip_path, 'zipball_not_found', $location, 'zipball', $fixture_id );
	}

	if ( 1 === preg_match( '#\A/contents/(.+)\z#', $sub_path, $contents_match ) ) {
		$ref         = is_string( $query['ref'] ?? null ) ? $query['ref'] : (string) ( $repo['default_branch'] ?? 'main' );
		$target_path = trim( rawurldecode( $contents_match[1] ), '/' );
		$branch_data = $find_branch_ref( $ref );
		$directories = is_array( $branch_data['directories'] ?? null ) ? $branch_data['directories'] : array();
		if ( in_array( $target_path, $directories, true ) ) {
			return $send_json(
				200,
				array(
					array(
						'name' => basename( $target_path ),
						'path' => $target_path,
						'type' => 'dir',
					),
				),
				'contents_dir',
				$fixture_id
			);
		}
		return $send_json( 404, array( 'message' => 'Not Found' ), 'contents_not_found', $fixture_id );
	}

	if ( '/hooks' === $sub_path || 1 === preg_match( '#\A/hooks/([1-9][0-9]*)(/pings)?\z#', $sub_path, $hook_match ) ) {
		if ( ! $has_auth_header ) {
			return $send_json( 401, array( 'message' => 'Requires authentication' ), 'hooks_unauthenticated', $fixture_id );
		}

		$hooks_errors = is_array( $repo['hooks_errors'] ?? null ) ? $repo['hooks_errors'] : array();
		$hook_err     = is_array( $hooks_errors[ $method ] ?? null )
			? $hooks_errors[ $method ]
			: ( is_array( $hooks_errors['*'] ?? null ) ? $hooks_errors['*'] : null );
		if ( null !== $hook_err ) {
			$err_status = is_int( $hook_err['status'] ?? null ) && $hook_err['status'] >= 400 && $hook_err['status'] <= 599
				? $hook_err['status']
				: 500;
			$err_msg    = is_string( $hook_err['message'] ?? null ) && '' !== $hook_err['message']
				? $hook_err['message']
				: 'Stubbed webhook error';
			return $send_json( $err_status, array( 'message' => $err_msg ), 'hooks_error_' . strtolower( $method ), $fixture_id );
		}

		$hooks_state_file = is_string( $manifest['hooks_state_file'] ?? null ) ? trim( $manifest['hooks_state_file'] ) : '';
		$sanitize_hook    = static function ( int $hook_id, array $payload ): array {
			$raw_config   = is_array( $payload['config'] ?? null ) ? $payload['config'] : array();
			$url          = is_string( $raw_config['url'] ?? null ) ? $raw_config['url'] : '';
			$content_type = is_string( $raw_config['content_type'] ?? null ) && '' !== $raw_config['content_type'] ? $raw_config['content_type'] : 'json';
			$insecure_ssl = is_scalar( $raw_config['insecure_ssl'] ?? null ) ? (string) $raw_config['insecure_ssl'] : '0';
			$raw_events   = is_array( $payload['events'] ?? null ) ? $payload['events'] : array( 'push' );
			$events       = array();
			foreach ( $raw_events as $event_name ) {
				if ( is_string( $event_name ) && '' !== $event_name ) {
					$events[] = $event_name;
				}
			}
			return array(
				'id'     => $hook_id,
				'name'   => is_string( $payload['name'] ?? null ) && '' !== $payload['name'] ? $payload['name'] : 'web',
				'active' => is_bool( $payload['active'] ?? null ) ? $payload['active'] : true,
				'events' => array() !== $events ? $events : array( 'push' ),
				// Never persist or echo inbound webhook signing secrets.
				'config' => array(
					'url'          => $url,
					'content_type' => $content_type,
					'insecure_ssl' => $insecure_ssl,
				),
			);
		};

		$sanitize_stored_hook = static function ( array $hook, int &$next_id ) use ( $sanitize_hook ): array {
			$raw_id  = $hook['id'] ?? null;
			$hook_id = is_int( $raw_id ) && $raw_id > 0
				? $raw_id
				: ( is_numeric( $raw_id ) && (int) $raw_id > 0 ? (int) $raw_id : 0 );
			if ( $hook_id <= 0 ) {
				$hook_id = $next_id;
				++$next_id;
			} elseif ( $hook_id >= $next_id ) {
				$next_id = $hook_id + 1;
			}
			return $sanitize_hook( $hook_id, $hook );
		};

		$sanitize_hook_list = static function ( array $raw_hooks, int &$next_id ) use ( $sanitize_stored_hook ): array {
			$sanitized = array();
			foreach ( $raw_hooks as $candidate ) {
				if ( is_array( $candidate ) ) {
					$sanitized[] = $sanitize_stored_hook( $candidate, $next_id );
				}
			}
			return $sanitized;
		};

		$with_hooks_state = static function ( callable $callback ) use ( $hooks_state_file, $full_name, $repo, $encode_json, $sanitize_hook_list ): mixed {
			$raw_initial = is_array( $repo['hooks'] ?? null ) ? array_values( array_filter( $repo['hooks'], 'is_array' ) ) : array();
			if ( '' === $hooks_state_file ) {
				$next_id       = 5001;
				$initial_hooks = $sanitize_hook_list( $raw_initial, $next_id );
				$state         = array(
					'next_id' => $next_id,
					'repos'   => array( $full_name => $initial_hooks ),
				);
				$outcome       = $callback( $state );
				return $outcome['result'];
			}

			$file = new SplFileObject( $hooks_state_file, 'c+b' );
			if ( ! $file->flock( LOCK_EX ) ) {
				throw new \RuntimeException( 'Could not lock stub hooks state file.' );
			}
			try {
				$raw = '';
				$file->rewind();
				while ( ! $file->eof() ) {
					$chunk = $file->fread( 65536 );
					if ( false === $chunk || '' === $chunk ) {
						break;
					}
					$raw .= $chunk;
				}
				$decoded     = '' !== trim( $raw ) ? json_decode( $raw, true ) : null;
				$state       = is_array( $decoded )
					? $decoded
					: array(
						'next_id' => 5001,
						'repos'   => array(),
					);
				$next_id     = is_int( $state['next_id'] ?? null ) && $state['next_id'] >= 5001 ? $state['next_id'] : 5001;
				$repos       = is_array( $state['repos'] ?? null ) ? $state['repos'] : array();
				$scrubbed    = false;
				$clean_repos = array();
				foreach ( $repos as $repo_key => $repo_hooks ) {
					if ( ! is_string( $repo_key ) || ! is_array( $repo_hooks ) ) {
						$scrubbed = true;
						continue;
					}
					$clean_list               = $sanitize_hook_list( $repo_hooks, $next_id );
					$clean_repos[ $repo_key ] = $clean_list;
					if ( $clean_list !== $repo_hooks ) {
						$scrubbed = true;
					}
				}
				$state['repos'] = $clean_repos;
				if ( ! array_key_exists( $full_name, $state['repos'] ) ) {
					$state['repos'][ $full_name ] = $sanitize_hook_list( $raw_initial, $next_id );
				}
				$state['next_id'] = $next_id;

				$outcome = $callback( $state );
				if ( ! empty( $outcome['dirty'] ) || $scrubbed ) {
					$file->ftruncate( 0 );
					$file->rewind();
					$file->fwrite( $encode_json( $state ) );
					$file->fflush();
				}
				return $outcome['result'];
			} finally {
				$file->flock( LOCK_UN );
			}
		};

		if ( '/hooks' === $sub_path && 'GET' === $method ) {
			$page = is_scalar( $query['page'] ?? null ) ? (int) $query['page'] : 1;
			if ( $page > 1 ) {
				return $send_json( 200, array(), 'hooks_list', $fixture_id );
			}
			$hooks = $with_hooks_state(
				static function ( array &$state ) use ( $full_name, $sanitize_hook ): array {
					$raw_list  = is_array( $state['repos'][ $full_name ] ?? null ) ? $state['repos'][ $full_name ] : array();
					$sanitized = array();
					foreach ( $raw_list as $entry ) {
						if ( is_array( $entry ) ) {
							$sanitized[] = $sanitize_hook( (int) ( $entry['id'] ?? 0 ), $entry );
						}
					}
					return array(
						'dirty'  => false,
						'result' => $sanitized,
					);
				}
			);
			return $send_json( 200, $hooks, 'hooks_list', $fixture_id );
		}

		if ( '/hooks' === $sub_path && 'POST' === $method ) {
			try {
				$decoded_body = json_decode( $read_request_body(), true, 32, JSON_THROW_ON_ERROR );
			} catch ( JsonException ) {
				return $send_json( 400, array( 'message' => 'Problems parsing JSON' ), 'hooks_create_invalid', $fixture_id );
			}
			if ( ! is_array( $decoded_body )
				|| ! is_array( $decoded_body['config'] ?? null )
				|| ! is_string( $decoded_body['config']['url'] ?? null )
				|| '' === trim( $decoded_body['config']['url'] ) ) {
				return $send_json( 422, array( 'message' => 'Validation Failed' ), 'hooks_create_invalid', $fixture_id );
			}
			$created = $with_hooks_state(
				static function ( array &$state ) use ( $full_name, $decoded_body, $sanitize_hook ): array {
					$hook_id                        = (int) $state['next_id'];
					$state['next_id']               = $hook_id + 1;
					$hook                           = $sanitize_hook( $hook_id, $decoded_body );
					$state['repos'][ $full_name ][] = $hook;
					return array(
						'dirty'  => true,
						'result' => $hook,
					);
				}
			);
			return $send_json( 201, $created, 'hooks_create', $fixture_id );
		}

		if ( isset( $hook_match[1] ) ) {
			$target_hook_id  = (int) $hook_match[1];
			$is_ping         = '/pings' === ( $hook_match[2] ?? '' );
			$find_hook_by_id = static function ( array &$state ) use ( $full_name, $target_hook_id ): array {
				foreach ( is_array( $state['repos'][ $full_name ] ?? null ) ? $state['repos'][ $full_name ] : array() as $candidate ) {
					if ( is_array( $candidate ) && (int) ( $candidate['id'] ?? 0 ) === $target_hook_id ) {
						return array(
							'dirty'  => false,
							'result' => $candidate,
						);
					}
				}
				return array(
					'dirty'  => false,
					'result' => null,
				);
			};

			if ( $is_ping && 'POST' === $method ) {
				$hook = $with_hooks_state( $find_hook_by_id );
				return is_array( $hook )
					? $send_no_content( 'hook_ping', $fixture_id )
					: $send_json( 404, array( 'message' => 'Not Found' ), 'hook_not_found', $fixture_id );
			}

			if ( ! $is_ping && 'GET' === $method ) {
				$hook = $with_hooks_state( $find_hook_by_id );
				return is_array( $hook )
					? $send_json( 200, $sanitize_hook( $target_hook_id, $hook ), 'hook_get', $fixture_id )
					: $send_json( 404, array( 'message' => 'Not Found' ), 'hook_not_found', $fixture_id );
			}

			if ( ! $is_ping && 'PATCH' === $method ) {
				try {
					$decoded_body = json_decode( $read_request_body(), true, 32, JSON_THROW_ON_ERROR );
				} catch ( JsonException ) {
					return $send_json( 400, array( 'message' => 'Problems parsing JSON' ), 'hook_update_invalid', $fixture_id );
				}
				if ( ! is_array( $decoded_body ) ) {
					return $send_json( 422, array( 'message' => 'Validation Failed' ), 'hook_update_invalid', $fixture_id );
				}
				$updated = $with_hooks_state(
					static function ( array &$state ) use ( $full_name, $target_hook_id, $decoded_body, $sanitize_hook ): array {
						$hooks = is_array( $state['repos'][ $full_name ] ?? null ) ? $state['repos'][ $full_name ] : array();
						foreach ( $hooks as $index => $candidate ) {
							if ( is_array( $candidate ) && (int) ( $candidate['id'] ?? 0 ) === $target_hook_id ) {
								$merged                                 = array_merge( $candidate, $decoded_body );
								$merged['config']                       = array_merge(
									is_array( $candidate['config'] ?? null ) ? $candidate['config'] : array(),
									is_array( $decoded_body['config'] ?? null ) ? $decoded_body['config'] : array()
								);
								$sanitized                              = $sanitize_hook( $target_hook_id, $merged );
								$state['repos'][ $full_name ][ $index ] = $sanitized;
								return array(
									'dirty'  => true,
									'result' => $sanitized,
								);
							}
						}
						return array(
							'dirty'  => false,
							'result' => null,
						);
					}
				);
				return is_array( $updated )
					? $send_json( 200, $updated, 'hook_update', $fixture_id )
					: $send_json( 404, array( 'message' => 'Not Found' ), 'hook_not_found', $fixture_id );
			}

			if ( ! $is_ping && 'DELETE' === $method ) {
				$deleted = $with_hooks_state(
					static function ( array &$state ) use ( $full_name, $target_hook_id ): array {
						$hooks     = is_array( $state['repos'][ $full_name ] ?? null ) ? $state['repos'][ $full_name ] : array();
						$remaining = array();
						$removed   = false;
						foreach ( $hooks as $candidate ) {
							if ( is_array( $candidate ) && (int) ( $candidate['id'] ?? 0 ) === $target_hook_id ) {
								$removed = true;
								continue;
							}
							$remaining[] = $candidate;
						}
						if ( $removed ) {
							$state['repos'][ $full_name ] = $remaining;
						}
						return array(
							'dirty'  => $removed,
							'result' => $removed,
						);
					}
				);
				return true === $deleted
					? $send_no_content( 'hook_delete', $fixture_id )
					: $send_json( 404, array( 'message' => 'Not Found' ), 'hook_not_found', $fixture_id );
			}
		}
	}

	return $send_json( 404, array( 'message' => 'Not Found' ), 'subroute_not_found', $fixture_id );
} )();
