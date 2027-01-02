<?php
/**
 * CI metadata and commit-message leak hygiene checker for pull requests.
 *
 * Reads pull_request fields from GITHUB_EVENT_PATH JSON and scans PR title,
 * PR body, PR branch (head.ref), and base..head commit messages for local
 * paths/links, automated-tool attribution markers, and provider secret token
 * prefixes while emitting strictly non-echoing failure diagnostics.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

$ran_booster_pr_metadata_status = ( static function (): int {
	$root = dirname( __DIR__ );
	$env  = static fn( string $key ): string => is_string( getenv( $key ) ) ? (string) getenv( $key ) : '';
	$fail = static function ( string $message, int $code = 2 ): int {
		fwrite( STDERR, "::error::PR metadata hygiene check failed: {$message}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Emit non-echoing CLI diagnostic to stderr.
		return $code;
	};

	$matches = static function ( string $pattern, #[\SensitiveParameter] string $subject ): bool {
		$result = preg_match( $pattern, $subject );
		if ( false === $result ) {
			throw new RuntimeException( 'regex evaluation failed.' );
		}
		return 1 === $result;
	};

	/** @return array{string, string, string, string, string} */
	$parse_event = static function ( #[\SensitiveParameter] string $json ) use ( $matches ): array {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['pull_request'] ) || ! is_array( $decoded['pull_request'] ) ) {
			throw new RuntimeException( 'GITHUB_EVENT_PATH must contain a valid pull_request JSON object.' );
		}
		$pr       = $decoded['pull_request'];
		$title    = $pr['title'] ?? null;
		$body     = array_key_exists( 'body', $pr ) ? $pr['body'] : '';
		$head_ref = is_array( $pr['head'] ?? null ) ? ( $pr['head']['ref'] ?? null ) : null;
		$base_sha = is_array( $pr['base'] ?? null ) ? ( $pr['base']['sha'] ?? null ) : null;
		$head_sha = is_array( $pr['head'] ?? null ) ? ( $pr['head']['sha'] ?? null ) : null;
		if ( ! is_string( $title ) || ( null !== $body && ! is_string( $body ) ) || ! is_string( $head_ref ) || ! is_string( $base_sha ) || ! is_string( $head_sha ) ) {
			throw new RuntimeException( 'pull_request payload is missing required metadata fields.' );
		}
		$base_sha = trim( $base_sha );
		$head_sha = trim( $head_sha );
		if ( ! $matches( '/^[0-9a-f]{40}$/i', $base_sha ) || ! $matches( '/^[0-9a-f]{40}$/i', $head_sha ) ) {
			throw new RuntimeException( 'pull_request base.sha and head.sha must be full 40-character commit SHAs.' );
		}
		return array( $title, (string) $body, $head_ref, $base_sha, $head_sha );
	};

	$rules = array(
		'local-path'    => '~(?<![A-Za-z0-9._-])(?:/Users/|/home/|/private/tmp(?![A-Za-z0-9._-])|/var/folders(?![A-Za-z0-9._-]))|(?i:\bfile://|\bt3-thread:|\bLocal(?: |%20)Sites\b|\.local(?![a-z0-9_-]))|(?<![A-Za-z0-9_])[A-Za-z]:\\\\~',
		'attribution'   => '~(?i:(?:^|\b)Co-Authored-By\s*:|\bGenerated\s+(?:with|by)\b|\b(?:Anthropic|Claude|OpenAI|ChatGPT|Codex|Gemini|Antigravity|Copilot|Windsurf|Aider)\b|\bGPT-[0-9][A-Za-z0-9.-]*\b|\b(?:Opus|Sonnet|Haiku)\s*[0-9](?:\.[0-9])?\b|\bCursor\s+(?:AI|Agent|IDE|Composer)\b|@codesmith-bot\b)~',
		'secret-prefix' => '~(?<![A-Za-z0-9_])(?:(?:gh[pousr]|github_pat)_[A-Za-z0-9_]{8,}|(?:ATBB|ATATT|ATCTT)[A-Za-z0-9_-]{8,}|whsec_[A-Za-z0-9+/=_-]{12,}|AKIA[0-9A-Z]{16}(?![A-Za-z0-9])|sk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,})~',
	);

	// Anchored whole-line exemptions for stock bot metadata (Release Please footer and Dependabot trailer).
	$allowed_attribution_line = '/^(?:This PR was generated with \[Release Please\]\(https:\/\/github\.com\/googleapis\/release-please\)\. See \[documentation\]\(https:\/\/github\.com\/googleapis\/release-please#release-please\)\.|Co-Authored-By\s*:\s*dependabot\[bot\]\s*<[0-9]+\+dependabot\[bot\]@users\.noreply\.github\.com>)$/i';

	/** @return list<array{string, int, string}> */
	$scan_text = static function ( string $field, #[\SensitiveParameter] string $text ) use ( $rules, $allowed_attribution_line, $matches ): array {
		if ( '' === $text ) {
			return array();
		}
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		if ( ! is_array( $lines ) ) {
			throw new RuntimeException( 'line splitting failed.' );
		}
		$found = array();
		foreach ( $lines as $index => $line ) {
			$attribution_allowed = $matches( $allowed_attribution_line, trim( $line ) );
			foreach ( $rules as $category => $pattern ) {
				if ( ( 'attribution' !== $category || ! $attribution_allowed ) && $matches( $pattern, $line ) ) {
					$found[] = array( $field, $index + 1, $category );
				}
			}
		}
		return $found;
	};

	$repo_dir = '' !== $env( 'PR_REPO_DIR' ) ? $env( 'PR_REPO_DIR' ) : $root;

	/** @param list<string> $arguments Git subcommand and arguments. */
	$git = static function ( array $arguments ) use ( $repo_dir ): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Read git commit metadata with a fixed argument vector and no shell.
		$process = proc_open( array_values( array_merge( array( 'git', '-C', $repo_dir ), $arguments ) ), array( array( 'file', '/dev/null', 'r' ), array( 'pipe', 'w' ), array( 'file', '/dev/null', 'w' ) ), $pipes );
		if ( ! is_resource( $process ) ) {
			return null;
		}
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close local process pipe.
		return 0 === proc_close( $process ) && is_string( $output ) ? $output : null;
	};

	try {
		$event_path = trim( $env( 'GITHUB_EVENT_PATH' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local GitHub Actions event JSON file.
		$event_raw = ( '' !== $event_path && is_file( $event_path ) && is_readable( $event_path ) ) ? file_get_contents( $event_path ) : false;
		if ( ! is_string( $event_raw ) ) {
			throw new RuntimeException( 'GITHUB_EVENT_PATH must point to a readable event JSON file.' );
		}
		list( $title, $body, $head_ref, $base_sha, $head_sha ) = $parse_event( $event_raw );
		if ( null === $git( array( 'merge-base', $base_sha . '^{commit}', $head_sha . '^{commit}' ) ) ) {
			return $fail( 'unable to resolve base..head commit history (ensure full fetch-depth: 0 checkout).' );
		}
		$raw_commits = $git( array( 'log', '-z', '--format=%H%n%B', $base_sha . '..' . $head_sha ) );
		if ( null === $raw_commits ) {
			return $fail( 'git log failed for resolved commit range.' );
		}
		$violations   = array_merge( $scan_text( 'PR title', $title ), $scan_text( 'PR body', $body ), $scan_text( 'PR branch', $head_ref ) );
		$commit_count = 0;
		foreach ( explode( "\0", $raw_commits ) as $entry ) {
			if ( strlen( $entry ) < 41 || ! $matches( '/^[0-9a-f]{40}$/i', substr( $entry, 0, 40 ) ) ) {
				continue;
			}
			++$commit_count;
			$violations = array_merge( $violations, $scan_text( 'commit ' . substr( $entry, 0, 12 ), substr( $entry, 41 ) ) );
		}
	} catch ( RuntimeException $e ) {
		return $fail( $e->getMessage() );
	}

	if ( array() !== $violations ) {
		foreach ( $violations as list( $field, $line_number, $category ) ) {
			$fail( sprintf( '%s line %d matched forbidden %s pattern.', $field, $line_number, $category ), 1 );
		}
		return 1;
	}

	fwrite( STDOUT, sprintf( "PR metadata hygiene check passed (title, body, branch, %d commit(s)).\n", $commit_count ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Emit concise CLI pass summary to stdout.
	return 0;
} )();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The closure returns only an integer CLI status.
exit( $ran_booster_pr_metadata_status );
